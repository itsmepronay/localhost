# localhost

A self-contained PHP workspace dashboard for `/var/www/html` that automatically lists every local project directory and displays its latest Git push and remote sync status.

## Features

- **Automatic directory discovery**: Any new project folder added to `/var/www/html` appears automatically with stack detection (`WordPress`, `Astro`, `PHP`, `Next.js`, `Laravel`, `Node.js`, `Static HTML`, etc.).
- **Nginx virtual host detection**: Reads `/etc/nginx/sites-enabled/*` to link custom local domains (e.g. `velocityark.local`) directly.
- **Last Git push & sync info**: Reads `.git/logs/refs/remotes/` for exact `update by push` timestamps, branch, commit SHA, author, and message, plus ahead/behind and uncommitted file counts.
- **Fluid interactive UI**: Built with spring physics, a draggable interruptible inspector sheet with recent commit history, spring-animated segmented filters, grid/list toggle, live JSON refresh (`?format=json`), and automatic Light/Dark mode.
