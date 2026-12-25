<?php
declare(strict_types=1);

if (!isset($initialPayload) || !is_array($initialPayload)) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

use Localhost\Http\Response;

/** @var array<string, mixed> $initialPayload */
$host = (string)($initialPayload['host'] ?? 'localhost');
$root = (string)($initialPayload['root'] ?? '/var/www/html');
$phpVersion = (string)($initialPayload['php_version'] ?? PHP_VERSION);
$initialJson = Response::encodeForScript($initialPayload);
$assetDir = dirname(__DIR__);
$assetUrl = static function (string $relPath) use ($assetDir): string {
    $full = $assetDir . '/' . ltrim($relPath, '/');
    $ver = is_file($full) ? (string)(@filemtime($full) ?: 1) : '1';
    return $relPath . '?v=' . $ver;
};
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Localhost — Developer Command Center</title>
<meta name="description" content="Local developer command center — auto-discovered projects, Git health, and local services.">
<meta name="theme-color" content="#080D20" media="(prefers-color-scheme: dark)">
<meta name="theme-color" content="#F3F4F6" media="(prefers-color-scheme: light)">
<link rel="icon" type="image/svg+xml" href="<?= Response::escapeHtml($assetUrl('assets/branding/favicon.svg')) ?>">
<script>
  (function () {
    var saved = localStorage.getItem('localhost-theme');
    var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    document.documentElement.setAttribute('data-theme', saved || (prefersDark ? 'dark' : 'light'));
  })();
</script>
<link rel="stylesheet" href="<?= Response::escapeHtml($assetUrl('assets/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= Response::escapeHtml($assetUrl('assets/css/layout.css')) ?>">
<link rel="stylesheet" href="<?= Response::escapeHtml($assetUrl('assets/css/components.css')) ?>">
</head>
<body>
  <a href="#projects-container" class="skip-link">Skip to projects</a>

  <header class="topbar" role="banner">
    <div class="topbar-inner">
      <div class="brand">
        <img
          class="brand-symbol"
          src="<?= Response::escapeHtml($assetUrl('assets/branding/localhost-symbol.svg')) ?>"
          width="36"
          height="36"
          alt=""
          decoding="async"
        >
        <div class="brand-copy">
          <div class="brand-row">
            <h1 class="brand-title">Localhost</h1>
            <span class="brand-path"><?= Response::escapeHtml($root) ?></span>
          </div>
          <p class="brand-subtitle">Local developer command center — auto-discovered projects, Git health, and local services.</p>
        </div>
      </div>

      <div class="topbar-actions" id="topbar-actions">
        <button type="button" class="btn btn-cmd" id="cmd-palette-btn" aria-label="Open command palette (Ctrl+K)" title="Command palette (Ctrl+K / Cmd+K)">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
          </svg>
          <span>Command</span>
          <kbd>⌘K</kbd>
        </button>

        <div class="refresh-group">
          <select id="auto-refresh-select" class="select-compact" aria-label="Auto-refresh interval" title="Auto-refresh interval">
            <option value="0">Auto: Off</option>
            <option value="30">Auto: 30s</option>
            <option value="60">Auto: 1m</option>
            <option value="120">Auto: 2m</option>
          </select>
          <button type="button" class="btn" id="refresh-btn" title="Rescan workspace and Git status (R)" aria-label="Refresh workspace">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M21 12a9 9 0 1 1-2.64-6.36"/><polyline points="21 3 21 9 15 9"/>
            </svg>
            <span class="btn-label">Refresh</span>
          </button>
        </div>

        <button type="button" class="btn btn-icon" id="theme-btn" aria-label="Switch light or dark theme" title="Switch theme">
          <svg id="theme-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"></svg>
        </button>
      </div>
    </div>
  </header>

  <main class="shell" id="main-shell">
    <div id="error-banner" class="banner banner-error" role="alert" hidden></div>

    <!-- Summary Metrics (clickable to filter) -->
    <section class="metrics-grid" aria-label="Workspace summary">
      <button type="button" class="metric-card" data-metric-filter="all" aria-pressed="true">
        <span class="metric-label">Projects</span>
        <span class="metric-value" id="metric-total">0</span>
        <span class="metric-meta" id="metric-total-sub">Discovered in root</span>
      </button>

      <button type="button" class="metric-card" data-metric-filter="git" aria-pressed="false">
        <span class="metric-label">Git repositories</span>
        <span class="metric-value" id="metric-git">0</span>
        <span class="metric-meta" id="metric-git-sub">Tracked locally</span>
      </button>

      <button type="button" class="metric-card" data-metric-filter="attention" aria-pressed="false">
        <span class="metric-label">Needs attention</span>
        <span class="metric-value" id="metric-attention">0</span>
        <span class="metric-meta" id="metric-attention-sub">Dirty, ahead, behind, or issues</span>
      </button>

      <button type="button" class="metric-card" id="metric-services-btn" aria-expanded="false" aria-controls="services-panel">
        <span class="metric-label">Local services</span>
        <span class="metric-value" id="metric-services">—</span>
        <span class="metric-meta" id="metric-services-sub">Inspect health</span>
      </button>
    </section>

    <!-- Collapsible Local Service Health Panel -->
    <section class="services-panel" id="services-panel" aria-label="Local service health" hidden>
      <div class="services-head">
        <div>
          <h2>Local service health</h2>
          <p id="services-timestamp">Checks distinguish listening ports, Unix sockets, and HTTP responses.</p>
        </div>
        <button type="button" class="btn btn-sm" id="refresh-services-btn">Recheck services</button>
      </div>
      <div class="services-list" id="services-list"></div>
    </section>

    <!-- Search, Filters, Sort, and Layout Switcher -->
    <section class="controls-bar" aria-label="Filter and sort projects">
      <div class="search-box">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
        </svg>
        <input type="search" id="search-input" placeholder="Search projects, aliases, branches, commits..." autocomplete="off" aria-label="Search projects">
        <kbd aria-hidden="true">/</kbd>
      </div>

      <div class="filter-controls">
        <div class="segmented" id="status-filter-group" role="group" aria-label="Project status filter">
          <button type="button" class="seg-btn" data-filter="all" aria-pressed="true">All</button>
          <button type="button" class="seg-btn" data-filter="favorites" aria-pressed="false">Favorites</button>
          <button type="button" class="seg-btn" data-filter="git" aria-pressed="false">Git</button>
          <button type="button" class="seg-btn" data-filter="attention" aria-pressed="false">Attention</button>
          <button type="button" class="seg-btn" data-filter="archived" aria-pressed="false">Archived</button>
        </div>

        <select id="stack-filter" class="select-input" aria-label="Filter by technology stack">
          <option value="all">All stacks</option>
        </select>

        <select id="sort-select" class="select-input" aria-label="Sort projects">
          <option value="activity">Sort: Recent activity</option>
          <option value="name">Sort: Name (A–Z)</option>
          <option value="git">Sort: Git health</option>
        </select>

        <div class="view-switcher" role="group" aria-label="Layout view">
          <button type="button" class="view-btn" data-view="grid" aria-pressed="true" aria-label="Grid view" title="Grid view">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/>
              <rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>
            </svg>
          </button>
          <button type="button" class="view-btn" data-view="list" aria-pressed="false" aria-label="List view" title="List view">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/>
            </svg>
          </button>
        </div>
      </div>
    </section>

    <div class="active-filters-bar" id="active-filters-bar" hidden></div>

    <!-- Discovered Projects -->
    <section class="projects-container view-grid" id="projects-container" aria-live="polite" aria-label="Local projects"></section>

    <footer class="footer">
      <span>New directories added to <code><?= Response::escapeHtml($root) ?></code> appear automatically.</span>
      <span id="footer-meta">PHP <?= Response::escapeHtml($phpVersion) ?></span>
    </footer>
  </main>

  <!-- Project Inspector Drawer (keyboard + drag-to-dismiss) -->
  <div class="scrim" id="inspector-scrim" aria-hidden="true"></div>
  <aside class="inspector" id="inspector-panel" role="dialog" aria-modal="true" aria-labelledby="inspector-title" aria-hidden="true" tabindex="-1">
    <div class="inspector-header" id="inspector-drag-handle">
      <div class="drag-pill" aria-hidden="true"></div>
      <div class="inspector-title-row">
        <div class="inspector-heading">
          <h2 id="inspector-title"></h2>
          <p id="inspector-subtitle"></p>
        </div>
        <button type="button" class="btn btn-icon" id="inspector-close" aria-label="Close project inspector">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>
    </div>
    <div class="inspector-body" id="inspector-body"></div>
  </aside>

  <!-- Command Palette (Ctrl/Cmd + K) -->
  <div class="palette-backdrop" id="palette-backdrop" aria-hidden="true" hidden>
    <div class="palette" id="palette-dialog" role="dialog" aria-modal="true" aria-label="Command palette">
      <div class="palette-input-wrap">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
        </svg>
        <input type="text" id="palette-input" placeholder="Type a project name or command..." autocomplete="off" aria-label="Command palette search">
        <kbd>Esc</kbd>
      </div>
      <ul class="palette-list" id="palette-list" role="listbox" aria-label="Commands"></ul>
      <div class="palette-footer">
        <span><kbd>↑</kbd><kbd>↓</kbd> Navigate</span>
        <span><kbd>↵</kbd> Run</span>
        <span><kbd>Esc</kbd> Close</span>
      </div>
    </div>
  </div>

  <div class="toast" id="toast" role="status" aria-live="polite"></div>

  <script id="initial-workspace-data" type="application/json"><?= $initialJson ?></script>
  <script src="<?= Response::escapeHtml($assetUrl('assets/js/tech-icons.js')) ?>" defer></script>
  <script src="<?= Response::escapeHtml($assetUrl('assets/js/inspector.js')) ?>" defer></script>
  <script src="<?= Response::escapeHtml($assetUrl('assets/js/command-palette.js')) ?>" defer></script>
  <script src="<?= Response::escapeHtml($assetUrl('assets/js/project-list.js')) ?>" defer></script>
  <script src="<?= Response::escapeHtml($assetUrl('assets/js/app.js')) ?>" defer></script>
</body>
</html>
