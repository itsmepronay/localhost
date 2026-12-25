(function (window, document) {
  'use strict';

  const initialEl = document.getElementById('initial-workspace-data');
  let workspace = initialEl ? JSON.parse(initialEl.textContent || '{}') : { projects: [], counts: {}, stacks: {}, services: {} };
  const csrfToken = workspace.csrf_token || '';

  const state = {
    search: '',
    filter: 'all',
    stack: 'all',
    sort: localStorage.getItem('localhost-sort') || 'activity',
    view: localStorage.getItem('localhost-view') === 'list' ? 'list' : 'grid',
    autoRefreshSec: Number(localStorage.getItem('localhost-autorefresh') || 0),
    servicesOpen: false,
    isRefreshing: false,
    isRefreshingServices: false
  };

  // Merge any browser-local preference fallback if server storage was read-only
  const LOCAL_PREF_KEY = 'localhost-project-prefs-v1';
  function getLocalPrefs() {
    try {
      return JSON.parse(localStorage.getItem(LOCAL_PREF_KEY) || '{}') || {};
    } catch (_) {
      return {};
    }
  }

  function applyLocalPrefFallback(ws) {
    if (ws.preferences_writable) return;
    const local = getLocalPrefs();
    (ws.projects || []).forEach(p => {
      if (local[p.name]) {
        p.preferences = Object.assign({}, p.preferences, local[p.name]);
        p.display_name = p.preferences.alias ? p.preferences.alias : p.name;
      }
    });
  }

  applyLocalPrefFallback(workspace);

  // DOM references
  const containerEl = document.getElementById('projects-container');
  const searchEl = document.getElementById('search-input');
  const stackSelect = document.getElementById('stack-filter');
  const sortSelect = document.getElementById('sort-select');
  const autoRefreshSelect = document.getElementById('auto-refresh-select');
  const refreshBtn = document.getElementById('refresh-btn');
  const themeBtn = document.getElementById('theme-btn');
  const themeIcon = document.getElementById('theme-icon');
  const cmdPaletteBtn = document.getElementById('cmd-palette-btn');
  const errorBanner = document.getElementById('error-banner');
  const footerMeta = document.getElementById('footer-meta');
  const activeFiltersBar = document.getElementById('active-filters-bar');
  const servicesPanel = document.getElementById('services-panel');
  const servicesListEl = document.getElementById('services-list');
  const servicesTsEl = document.getElementById('services-timestamp');
  const metricServicesBtn = document.getElementById('metric-services-btn');
  const refreshServicesBtn = document.getElementById('refresh-services-btn');
  const toastEl = document.getElementById('toast');

  const filterButtons = Array.from(document.querySelectorAll('#status-filter-group .seg-btn'));
  const metricFilterButtons = Array.from(document.querySelectorAll('[data-metric-filter]'));
  const viewButtons = Array.from(document.querySelectorAll('.view-btn'));

  let toastTimer = null;
  function showToast(msg) {
    toastEl.textContent = msg;
    toastEl.classList.add('is-shown');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toastEl.classList.remove('is-shown'), 2000);
  }

  function showError(msg) {
    if (!msg) {
      errorBanner.hidden = true;
      errorBanner.textContent = '';
      return;
    }
    errorBanner.hidden = false;
    errorBanner.innerHTML = `<span>${escapeHtml(msg)}</span><button type="button" class="btn btn-sm" id="dismiss-error-btn">Dismiss</button>`;
    const dismiss = document.getElementById('dismiss-error-btn');
    if (dismiss) dismiss.addEventListener('click', () => showError(null));
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatRelative(unixSec) {
    if (!unixSec) return 'unknown';
    const diff = Math.floor(Date.now() / 1000) - unixSec;
    if (diff < 60) return 'just now';
    if (diff < 3600) return Math.floor(diff / 60) + 'm ago';
    if (diff < 86400) return Math.floor(diff / 3600) + 'h ago';
    if (diff < 86400 * 30) return Math.floor(diff / 86400) + 'd ago';
    return formatExact(unixSec);
  }

  function formatExact(unixSec) {
    if (!unixSec) return '—';
    return new Date(unixSec * 1000).toLocaleString(undefined, {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit'
    });
  }

  async function copyText(text) {
    try {
      await navigator.clipboard.writeText(text);
      showToast('Copied to clipboard');
    } catch (_) {
      showToast('Clipboard unavailable');
    }
  }

  function renderThemeIcon(theme) {
    if (theme === 'dark') {
      themeIcon.innerHTML = '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>';
    } else {
      themeIcon.innerHTML = '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>';
    }
  }

  function toggleTheme() {
    const current = document.documentElement.getAttribute('data-theme') || 'dark';
    const next = current === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    localStorage.setItem('localhost-theme', next);
    renderThemeIcon(next);
  }

  function recomputeCounts() {
    const projects = workspace.projects || [];
    let git = 0, attention = 0, favorites = 0, archived = 0;
    projects.forEach(p => {
      if (p.has_git) {
        git++;
        if (p.git && p.git.needs_attention) attention++;
      } else if (!p.readable) {
        attention++;
      }
      if (p.preferences?.favorite) favorites++;
      if (p.preferences?.status === 'archived') archived++;
    });
    workspace.counts = Object.assign({}, workspace.counts, {
      total: projects.length,
      git,
      attention,
      favorites,
      archived
    });
  }

  function renderMetrics() {
    recomputeCounts();
    const c = workspace.counts || {};
    document.getElementById('metric-total').textContent = String(c.total ?? 0);
    document.getElementById('metric-total-sub').textContent = c.favorites > 0
      ? `${c.favorites} favorite${c.favorites === 1 ? '' : 's'}, ${c.vhosts || 0} vhost`
      : `${c.vhosts || 0} custom vhost`;

    document.getElementById('metric-git').textContent = String(c.git ?? 0);
    document.getElementById('metric-git-sub').textContent = workspace.git_available === false
      ? 'Git executable unavailable'
      : `${(c.total || 0) - (c.git || 0)} without Git`;

    const attVal = c.attention ?? 0;
    document.getElementById('metric-attention').textContent = String(attVal);
    document.getElementById('metric-attention-sub').textContent = attVal === 0
      ? 'All tracked repos clean'
      : 'Modified, unpushed, or issues';

    const attCard = document.querySelector('[data-metric-filter="attention"]');
    if (attCard) attCard.classList.toggle('has-attention', attVal > 0);

    // Service metric
    const svc = workspace.services;
    if (!svc || !svc.configured) {
      document.getElementById('metric-services').textContent = 'Not set';
      document.getElementById('metric-services-sub').textContent = 'Configure in config.local.php';
    } else {
      const s = svc.summary || { total: 0, healthy: 0, down: 0 };
      document.getElementById('metric-services').textContent = `${s.healthy}/${s.total}`;
      document.getElementById('metric-services-sub').textContent = s.down > 0
        ? `${s.down} unreachable — click to view`
        : 'All checked signals responding';
    }

    metricFilterButtons.forEach(btn => {
      btn.setAttribute('aria-pressed', String(btn.dataset.metricFilter === state.filter));
    });
  }

  function renderServices() {
    const svc = workspace.services;
    if (!svc || !svc.configured) {
      servicesListEl.innerHTML = '<p class="insp-note" style="margin:0;">Service monitoring is not configured. Copy <code>config.local.php</code> to define local TCP ports, Unix sockets, or loopback HTTP health checks.</p>';
      return;
    }

    servicesTsEl.textContent = 'Last checked ' + formatExact(svc.checked_at) + ' — distinguishes ports, sockets, and HTTP health.';
    servicesListEl.innerHTML = (svc.items || []).map(item => {
      const cls = item.status === 'healthy' ? 'pill-ok' : (item.status === 'down' ? 'pill-error' : 'pill-neutral');
      const label = item.status === 'healthy' ? 'Healthy' : (item.status === 'down' ? 'Unreachable' : 'Unknown');
      return `
        <div class="service-item">
          <div class="service-top">
            <span class="service-name">${escapeHtml(item.name)}</span>
            <span class="pill ${cls}">${label}</span>
          </div>
          <span class="service-signal">${escapeHtml(item.signal_type)}${item.latency_ms !== null ? ' • ' + item.latency_ms + 'ms' : ''}</span>
          <span class="service-detail">${escapeHtml(item.detail)}</span>
        </div>
      `;
    }).join('');
  }

  function renderStackOptions() {
    const stacks = workspace.stacks || {};
    const prev = state.stack;
    const opts = ['<option value="all">All stacks</option>'];
    Object.keys(stacks).forEach(st => {
      opts.push(`<option value="${escapeHtml(st)}">${escapeHtml(st)} (${stacks[st]})</option>`);
    });
    stackSelect.innerHTML = opts.join('');
    stackSelect.value = Object.prototype.hasOwnProperty.call(stacks, prev) ? prev : 'all';
    state.stack = stackSelect.value;
  }

  function renderActiveFiltersBar(visibleCount) {
    const active = [];
    if (state.filter !== 'all') active.push('Filter: ' + state.filter);
    if (state.stack !== 'all') active.push('Stack: ' + state.stack);
    if (state.search.trim() !== '') active.push('Search: "' + state.search.trim() + '"');

    if (active.length === 0) {
      activeFiltersBar.hidden = true;
      return;
    }

    activeFiltersBar.hidden = false;
    activeFiltersBar.innerHTML = `
      <span>Showing ${visibleCount} of ${(workspace.projects || []).length} projects (${escapeHtml(active.join(', '))})</span>
      <button type="button" class="btn btn-sm" id="clear-filters-btn">Clear filters</button>
    `;
    const clearBtn = document.getElementById('clear-filters-btn');
    if (clearBtn) {
      clearBtn.addEventListener('click', () => {
        state.filter = 'all';
        state.stack = 'all';
        state.search = '';
        searchEl.value = '';
        stackSelect.value = 'all';
        syncControls();
        renderAll();
      });
    }
  }

  function syncControls() {
    filterButtons.forEach(b => b.setAttribute('aria-pressed', String(b.dataset.filter === state.filter)));
    viewButtons.forEach(b => b.setAttribute('aria-pressed', String(b.dataset.view === state.view)));
    containerEl.classList.toggle('view-grid', state.view === 'grid');
    containerEl.classList.toggle('view-list', state.view === 'list');
    sortSelect.value = state.sort;
    autoRefreshSelect.value = String(state.autoRefreshSec);
  }

  async function savePreferences(projectName, patch) {
    const proj = (workspace.projects || []).find(p => p.name === projectName);
    if (!proj) return;

    // Optimistic local update
    proj.preferences = Object.assign({}, proj.preferences, patch);
    proj.display_name = proj.preferences.alias ? proj.preferences.alias : proj.name;
    renderAll();
    inspector.refresh(proj);

    try {
      const res = await fetch('?action=preferences', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken
        },
        body: JSON.stringify({ project: projectName, preferences: patch })
      });
      const data = await res.json();
      if (!res.ok || !data.ok) {
        throw new Error(data.error || 'Failed to save preferences');
      }
      if (data.preference) {
        proj.preferences = data.preference;
        proj.display_name = proj.preferences.alias ? proj.preferences.alias : proj.name;
      }
      if (data.persisted === false) {
        const local = getLocalPrefs();
        local[projectName] = proj.preferences;
        localStorage.setItem(LOCAL_PREF_KEY, JSON.stringify(local));
        showToast('Saved locally in browser');
      } else {
        showToast('Preferences saved');
      }
      renderAll();
      inspector.refresh(proj);
    } catch (err) {
      // Fallback to browser storage so user never loses edits
      const local = getLocalPrefs();
      local[projectName] = proj.preferences;
      localStorage.setItem(LOCAL_PREF_KEY, JSON.stringify(local));
      showToast('Saved in browser storage');
    }
  }

  const inspector = window.LocalhostInspector.createInspector({
    onClose: () => renderAll(),
    onSavePreferences: savePreferences,
    onCopy: copyText,
    escapeHtml,
    formatRelative,
    formatExact
  });

  const palette = window.LocalhostCommandPalette.createCommandPalette({
    escapeHtml,
    getCommands: () => {
      const cmds = [];
      (workspace.projects || []).forEach(p => {
        cmds.push({
          title: 'Open ' + (p.display_name || p.name),
          meta: p.display_url,
          keywords: p.name + ' ' + p.stack + ' open website',
          run: () => window.open(p.url, '_blank', 'noopener')
        });
        cmds.push({
          title: 'Inspect ' + (p.display_name || p.name),
          meta: p.stack + (p.has_git && p.git ? ' • ' + p.git.health_label : ''),
          keywords: p.name + ' git commits info',
          run: () => inspector.open(p)
        });
        cmds.push({
          title: 'Copy path: ' + p.name,
          meta: p.path,
          keywords: p.name + ' copy path folder',
          run: () => copyText(p.path)
        });
      });

      cmds.push(
        { title: 'Refresh workspace', meta: 'Shortcut: R', keywords: 'reload rescan', run: () => refreshWorkspace(true) },
        { title: 'Filter: Needs attention', meta: 'Git & health', keywords: 'dirty ahead behind warning', run: () => { state.filter = 'attention'; syncControls(); renderAll(); } },
        { title: 'Filter: Favorites', meta: 'Starred projects', keywords: 'starred', run: () => { state.filter = 'favorites'; syncControls(); renderAll(); } },
        { title: 'Filter: Show all projects', meta: 'Reset filter', keywords: 'reset clear', run: () => { state.filter = 'all'; state.stack = 'all'; syncControls(); renderAll(); } },
        { title: 'Switch layout (Grid / List)', meta: 'Current: ' + state.view, keywords: 'view cards table', run: () => setView(state.view === 'grid' ? 'list' : 'grid') },
        { title: 'Toggle Light / Dark theme', meta: 'Appearance', keywords: 'dark light mode', run: toggleTheme },
        { title: 'Toggle Local Services panel', meta: 'Health checks', keywords: 'nginx php mysql', run: toggleServicesPanel }
      );
      return cmds;
    }
  });

  function renderAll() {
    renderMetrics();
    renderServices();
    const visible = window.LocalhostProjectList.renderProjectList(containerEl, workspace.projects || [], state, {
      escapeHtml,
      formatRelative,
      formatExact,
      selectedProject: inspector.getProjectName()
    });
    renderActiveFiltersBar(visible);
    footerMeta.textContent = `PHP ${workspace.php_version || ''} • Last refresh ${formatExact(workspace.generated_at)}`;
    if (workspace.scan_error) {
      showError(workspace.scan_error);
    }
  }

  function setView(mode) {
    state.view = mode;
    localStorage.setItem('localhost-view', mode);
    syncControls();
  }

  function toggleServicesPanel() {
    state.servicesOpen = !state.servicesOpen;
    servicesPanel.hidden = !state.servicesOpen;
    metricServicesBtn.setAttribute('aria-expanded', String(state.servicesOpen));
  }

  async function refreshWorkspace(manual = false) {
    if (state.isRefreshing) return;
    state.isRefreshing = true;
    refreshBtn.classList.add('is-loading');
    refreshBtn.disabled = true;

    try {
      const url = manual ? '?format=json&refresh=1' : '?format=json';
      const res = await fetch(url, { cache: 'no-store' });
      if (!res.ok) throw new Error('Server returned HTTP ' + res.status);
      const next = await res.json();
      applyLocalPrefFallback(next);
      workspace = next;
      showError(null);
      renderStackOptions();
      renderAll();
      if (inspector.isOpen()) {
        const updated = (workspace.projects || []).find(p => p.name === inspector.getProjectName());
        if (updated) inspector.refresh(updated);
      }
      if (manual) showToast('Workspace refreshed');
    } catch (err) {
      showError('Refresh failed (' + (err.message || 'network error') + '). Showing last loaded workspace data.');
    } finally {
      state.isRefreshing = false;
      refreshBtn.classList.remove('is-loading');
      refreshBtn.disabled = false;
    }
  }

  async function refreshServicesOnly() {
    if (state.isRefreshingServices) return;
    state.isRefreshingServices = true;
    refreshServicesBtn.disabled = true;
    try {
      const res = await fetch('?action=services', { cache: 'no-store' });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const payload = await res.json();
      if (payload.ok && payload.services) {
        workspace.services = payload.services;
        renderMetrics();
        renderServices();
        showToast('Services rechecked');
      }
    } catch (_) {
      showToast('Service check failed');
    } finally {
      state.isRefreshingServices = false;
      refreshServicesBtn.disabled = false;
    }
  }

  // Auto-refresh timer (pauses when tab is hidden)
  let autoTimer = null;
  function configureAutoRefresh() {
    clearInterval(autoTimer);
    autoTimer = null;
    if (state.autoRefreshSec > 0) {
      autoTimer = setInterval(() => {
        if (!document.hidden && !state.isRefreshing) {
          refreshWorkspace(false);
        }
      }, state.autoRefreshSec * 1000);
    }
  }

  // Event bindings
  themeBtn.addEventListener('click', toggleTheme);
  refreshBtn.addEventListener('click', () => refreshWorkspace(true));
  cmdPaletteBtn.addEventListener('click', () => palette.open(cmdPaletteBtn));
  metricServicesBtn.addEventListener('click', toggleServicesPanel);
  refreshServicesBtn.addEventListener('click', refreshServicesOnly);

  metricFilterButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      state.filter = btn.dataset.metricFilter;
      syncControls();
      renderAll();
    });
  });

  filterButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      state.filter = btn.dataset.filter;
      syncControls();
      renderAll();
    });
  });

  viewButtons.forEach(btn => {
    btn.addEventListener('click', () => setView(btn.dataset.view));
  });

  stackSelect.addEventListener('change', () => {
    state.stack = stackSelect.value;
    renderAll();
  });

  sortSelect.addEventListener('change', () => {
    state.sort = sortSelect.value;
    localStorage.setItem('localhost-sort', state.sort);
    renderAll();
  });

  autoRefreshSelect.addEventListener('change', () => {
    state.autoRefreshSec = Number(autoRefreshSelect.value) || 0;
    localStorage.setItem('localhost-autorefresh', String(state.autoRefreshSec));
    configureAutoRefresh();
  });

  searchEl.addEventListener('input', () => {
    state.search = searchEl.value;
    renderAll();
  });

  containerEl.addEventListener('click', (e) => {
    const favBtn = e.target.closest('[data-fav]');
    if (favBtn) {
      e.stopPropagation();
      const name = favBtn.getAttribute('data-fav');
      const proj = (workspace.projects || []).find(p => p.name === name);
      if (proj) savePreferences(name, { favorite: !proj.preferences?.favorite });
      return;
    }

    const copyPathBtn = e.target.closest('[data-copy-path]');
    if (copyPathBtn) {
      e.stopPropagation();
      copyText(copyPathBtn.getAttribute('data-copy-path'));
      return;
    }

    if (e.target.closest('[data-stop-card="true"]')) return;

    const card = e.target.closest('.project-card');
    if (!card) return;
    const name = card.getAttribute('data-project');
    const proj = (workspace.projects || []).find(p => p.name === name);
    if (proj) {
      inspector.open(proj, card);
      renderAll();
    }
  });

  containerEl.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const card = e.target.closest('.project-card');
    if (!card || e.target.closest('a, button')) return;
    e.preventDefault();
    const name = card.getAttribute('data-project');
    const proj = (workspace.projects || []).find(p => p.name === name);
    if (proj) {
      inspector.open(proj, card);
      renderAll();
    }
  });

  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      if (palette.isOpen()) palette.close();
      else palette.open(document.activeElement);
      return;
    }

    if (e.key === 'Escape') {
      if (palette.isOpen()) { palette.close(); return; }
      if (inspector.isOpen()) { inspector.close(); return; }
    }

    if (e.target && ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) {
      if (e.key === 'Escape' && e.target === searchEl) {
        searchEl.value = '';
        state.search = '';
        searchEl.blur();
        renderAll();
      }
      return;
    }

    if (e.key === '/') {
      e.preventDefault();
      searchEl.focus();
    } else if (e.key === 'r' || e.key === 'R') {
      e.preventDefault();
      refreshWorkspace(true);
    }
  });

  // CSP-safe fallback handler for any missing technology SVG asset
  document.addEventListener('error', (e) => {
    const img = e.target;
    if (img && img.tagName === 'IMG' && img.dataset && img.dataset.fallbackSrc && img.getAttribute('src') !== img.dataset.fallbackSrc) {
      img.setAttribute('src', img.dataset.fallbackSrc);
    }
  }, true);

  // Initial boot
  renderThemeIcon(document.documentElement.getAttribute('data-theme') || 'dark');
  renderStackOptions();
  syncControls();
  renderAll();
  configureAutoRefresh();
})(window, document);
