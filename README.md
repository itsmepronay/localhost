# Localhost — Developer Command Center

A lightweight, modular PHP/HTML/CSS/vanilla JS developer dashboard for `/var/www/html` that automatically discovers local projects, inspects Git health and push history, maps Nginx virtual hosts, and monitors local services.

## Architecture

```text
/var/www/html/
├── index.php                     # Slim front controller (HTML view, JSON API, service checks, preferences)
├── config.local.php.example      # Optional local override template (copy to config.local.php)
├── app/
│   ├── Config.php                # Defaults + optional config.local.php loader
│   ├── WorkspaceScanner.php      # Safe directory discovery, exclusion rules, counts, sorting
│   ├── ProjectDetector.php       # Read-only technology stack & runtime manifest detection
│   ├── GitInspector.php          # Bounded-timeout read-only Git health & push reflog inspection
│   ├── NginxVhostDiscovery.php   # Parses /etc/nginx/sites-enabled/* for custom local domains
│   ├── PreferencesStore.php      # Atomic JSON storage for favorites, pins, notes, aliases, statuses
│   ├── ServiceMonitor.php        # Optional TCP port, Unix socket, and loopback HTTP checks
│   └── Http/
│       ├── Security.php          # Loopback guard, security headers, CSRF, path containment
│       └── Response.php          # JSON/HTML response helpers & safe escaping
├── views/
│   └── layout.php                # Semantic HTML5 shell, metrics, inspector, command palette
├── assets/
│   ├── css/
│   │   ├── tokens.css            # Charcoal & electric-lime dark/light design tokens
│   │   ├── layout.css            # Responsive grid, header, metrics, controls
│   │   └── components.css        # Cards, inspector drawer, service panel, command palette
│   └── js/
│       ├── app.js                # State, refresh/auto-refresh, preferences persistence, metrics
│       ├── project-list.js       # Combined filtering, sorting, grid/list rendering
│       ├── inspector.js          # Focus-managed, drag-to-dismiss project inspector
│       └── command-palette.js    # Keyboard-accessible Ctrl/Cmd+K command palette
├── storage/                      # Runtime user preferences (preferences.json, git-ignored)
└── tests/
    └── run.php                   # Automated PHP test suite
```

## Features

- **Automatic Project Discovery**: Lists every project folder in `/var/www/html` automatically while excluding internal dashboard directories (`app`, `views`, `assets`, `tests`, `storage`) and dotfiles.
- **Project Health Center**: Classifies Git repositories accurately into `clean`, `modified`, `untracked`, `ahead`, `behind`, `diverged`, `no_upstream`, `no_remote`, or `unavailable`. Explicitly notes that ahead/behind counts are based on locally cached remote-tracking refs.
- **Last Git Push Tracking**: Inspects `.git/logs/refs/remotes/` for exact `update by push` timestamps, branches, commit SHAs, authors, and messages, with fallback to cached remote refs or local `HEAD`.
- **Nginx Virtual Host Mapping**: Automatically detects custom `server_name` blocks in `/etc/nginx/sites-enabled/*` (e.g., `velocityark` → `http://velocityark.local/`).
- **Project Preferences**: Favorite, pin, add display aliases, write personal notes, and mark projects as `active`, `paused`, or `archived` (persisted in `storage/preferences.json`, with browser `localStorage` fallback if `storage/` is not writable).
- **Command Palette (`Ctrl+K` / `Cmd+K`)**: Keyboard-driven search across projects, URLs, paths, filters, layout switching, theme toggling, and refresh.
- **Local Service Monitoring**: Distinguishes between TCP listening ports, Unix sockets, and loopback HTTP health checks without fabricating status.
- **Auto-Refresh**: Optional 30s/1m/2m background refresh that pauses when the browser tab is hidden, prevents overlapping requests, and preserves last usable data on failure.

## Setup & Configuration

1. Ensure Nginx executes `/index.php` via PHP-FPM (`location = /index.php`) and lists `index.php` first in `index`.
2. Ensure `storage/` is writable by the PHP-FPM user (e.g., `www-data`) if you want server-side preference persistence:
   ```bash
   sudo mkdir -p /var/www/html/storage && sudo chown www-data:www-data /var/www/html/storage
   ```
3. Optional: Copy `config.local.php.example` to `config.local.php` to customize editor URI scheme (`vscode://file`, `cursor://file`), timezone, or monitored local services.

## Security Model

- **Loopback-only by default**: Requests from non-loopback IPs receive `403 Forbidden` unless `allow_remote_access` and a `remote_auth_token` are explicitly configured.
- **Path containment**: All project paths and preference updates are validated against `realpath($workspaceRoot)`.
- **Read-only Git & manifest inspection**: Never reads `.env`, `wp-config.php`, credentials, or private keys; Git runs via `proc_open` with array arguments, `GIT_TERMINAL_PROMPT=0`, and a 3-second timeout.
- **CSRF protection**: `POST /?action=preferences` requires a valid session `X-CSRF-Token` header verified with `hash_equals`.
- **Safe desktop actions**: Editor launch uses OS protocol links (`vscode://file/...`) and terminal integration copies a safe `cd` command rather than executing shell commands from the browser.

## Testing

Run the automated PHP test suite:

```bash
php tests/run.php
```

Check syntax across all PHP files:

```bash
find index.php app views tests -name '*.php' -exec php -l {} +
```

## Credits & Icon Attribution

- **Technology & framework logos**: Official full-color SVG logos bundled locally under `assets/icons/tech/` from [Coloured Icons](https://github.com/dheereshag/coloured-icons) (`v1.9.7`, MIT License — see `assets/icons/tech/LICENSE-COLOURED-ICONS.txt`).
- **Offline-first rendering**: All logos are served locally via `<img>` elements (`object-fit: contain`) with zero external CDN dependency, and fall back to `assets/icons/tech/folder.svg` for unknown technologies.

## Troubleshooting

- **Git shows `Unavailable` or ownership errors**: `GitInspector` passes `-c safe.directory=<repo>` automatically, so verify the web server user (`www-data`) has read/execute (`o+rx`) permissions on the project's `.git` directory.
- **Preferences save only in browser**: Make `/var/www/html/storage` writable by `www-data`.
- **Internal folders (`app/`, `views/`, `tests/`, `storage/`)**: Block direct HTTP access to internal files in your Nginx `default` server block using exact path boundaries (so future projects like `/appstore/` are unaffected):
  ```nginx
  location ~* ^/(?:app|views|tests|storage)(?:/|$) {
      deny all;
      return 403;
  }
  location ~* ^/(?:\.git(?:/|$)|\.gitignore$|config\.local\.php(?:\.example)?$|README\.md$) {
      deny all;
      return 403;
  }
  ```
