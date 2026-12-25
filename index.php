<?php
declare(strict_types=1);

/**
 * Localhost Workspace Directory & Git Push Dashboard
 * Apple-inspired fluid interface: spring physics, direct manipulation,
 * translucent materials, and automatic /var/www/html discovery.
 */

date_default_timezone_set('Asia/Kolkata');

const WORKSPACE_ROOT = __DIR__;
const NGINX_SITES_DIR = '/etc/nginx/sites-enabled';

/**
 * Run a git command safely without shell interpolation.
 * Passes safe.directory so php-fpm (www-data) can inspect user-owned repos.
 *
 * @param string $repoPath
 * @param array<int, string> $args
 * @return array{ok: bool, out: string, err: string}
 */
function runGit(string $repoPath, array $args): array
{
    $cmd = array_merge(['git', '-c', 'safe.directory=' . $repoPath, '-C', $repoPath], $args);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = @proc_open($cmd, $descriptors, $pipes, null, ['LC_ALL' => 'C']);
    if (!is_resource($proc)) {
        return ['ok' => false, 'out' => '', 'err' => 'proc_open failed'];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($proc);
    return [
        'ok' => $exitCode === 0,
        'out' => trim((string)$stdout),
        'err' => trim((string)$stderr),
    ];
}

/**
 * Parse enabled Nginx vhosts to map project directories to custom local domains.
 *
 * @return array<string, string>
 */
function discoverNginxVhosts(string $workspaceRoot): array
{
    $map = [];
    if (!is_dir(NGINX_SITES_DIR) || !is_readable(NGINX_SITES_DIR)) {
        return $map;
    }

    $files = @scandir(NGINX_SITES_DIR);
    if (!is_array($files)) {
        return $map;
    }

    $normalizedRoot = rtrim($workspaceRoot, '/') . '/';

    foreach ($files as $file) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        $fullPath = NGINX_SITES_DIR . '/' . $file;
        if (!is_file($fullPath) || !is_readable($fullPath)) {
            continue;
        }
        $content = @file_get_contents($fullPath);
        if ($content === false) {
            continue;
        }

        $blocks = preg_split('/\bserver\s*\{/', $content);
        if (!is_array($blocks)) {
            continue;
        }
        array_shift($blocks);

        foreach ($blocks as $block) {
            $clean = preg_replace('/^\s*#.*$/m', '', $block) ?? $block;

            if (!preg_match('/\bserver_name\s+([^;]+);/', $clean, $snMatch)) {
                continue;
            }
            if (!preg_match('/\broot\s+([^;]+);/', $clean, $rootMatch)) {
                continue;
            }

            $serverNames = preg_split('/\s+/', trim($snMatch[1])) ?: [];
            $primaryHost = '';
            foreach ($serverNames as $name) {
                if ($name !== '' && $name !== '_' && $name !== 'localhost') {
                    $primaryHost = $name;
                    break;
                }
            }
            if ($primaryHost === '') {
                continue;
            }

            $rootPath = rtrim(trim($rootMatch[1]), '/');
            if (str_starts_with($rootPath, $normalizedRoot)) {
                $relative = substr($rootPath, strlen($normalizedRoot));
                $topFolder = explode('/', $relative)[0] ?? '';
                if ($topFolder !== '' && !isset($map[$topFolder])) {
                    $map[$topFolder] = 'http://' . $primaryHost . '/';
                }
            }
        }
    }

    return $map;
}

/**
 * Convert git remote URL (SSH or HTTPS) to a clickable browser URL when possible.
 */
function normalizeRemoteWebUrl(string $rawUrl): ?string
{
    $rawUrl = trim($rawUrl);
    if ($rawUrl === '') {
        return null;
    }

    if (preg_match('#^git@([^:]+):(.+?)(?:\.git)?$#', $rawUrl, $m)) {
        return 'https://' . $m[1] . '/' . ltrim($m[2], '/');
    }

    if (preg_match('#^ssh://(?:[^@]+@)?([^/]+)/(.+?)(?:\.git)?$#', $rawUrl, $m)) {
        return 'https://' . $m[1] . '/' . ltrim($m[2], '/');
    }

    if (preg_match('#^https?://#i', $rawUrl)) {
        return preg_replace('/\.git$/i', '', $rawUrl) ?: $rawUrl;
    }

    return null;
}

/**
 * Resolve the actual .git directory (handles standard dirs and worktree/submodule files).
 */
function resolveGitDir(string $projectPath): ?string
{
    $gitPath = $projectPath . '/.git';
    if (is_dir($gitPath)) {
        return $gitPath;
    }
    if (is_file($gitPath) && is_readable($gitPath)) {
        $content = trim((string)@file_get_contents($gitPath));
        if (str_starts_with($content, 'gitdir:')) {
            $rel = trim(substr($content, 7));
            $resolved = str_starts_with($rel, '/') ? $rel : $projectPath . '/' . $rel;
            if (is_dir($resolved)) {
                return $resolved;
            }
        }
    }
    return null;
}

/**
 * Scan .git/logs/refs/remotes recursively for the most recent "update by push" event.
 *
 * @return array{timestamp: int, branch: string, hash: string, actor: string, action: string}|null
 */
function findLastLocalPushEvent(string $gitDir): ?array
{
    $remoteLogsDir = $gitDir . '/logs/refs/remotes';
    if (!is_dir($remoteLogsDir) || !is_readable($remoteLogsDir)) {
        return null;
    }

    $latestPush = null;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($remoteLogsDir, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $fileInfo) {
        /** @var SplFileInfo $fileInfo */
        if (!$fileInfo->isFile() || !$fileInfo->isReadable()) {
            continue;
        }
        $filePath = $fileInfo->getPathname();
        $relBranch = ltrim(str_replace($remoteLogsDir, '', $filePath), '/');
        if ($relBranch === '' || str_ends_with($relBranch, '/HEAD')) {
            continue;
        }

        $lines = @file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }

        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = $lines[$i];
            if (!str_contains($line, "\tupdate by push")) {
                continue;
            }
            if (preg_match('/^[0-9a-f]{40}\s+([0-9a-f]{40})\s+(.+?)\s+<[^>]*>\s+(\d+)\s+[+-]\d{4}\t(.+)$/', $line, $m)) {
                $ts = (int)$m[3];
                if ($latestPush === null || $ts > $latestPush['timestamp']) {
                    $latestPush = [
                        'timestamp' => $ts,
                        'branch' => $relBranch,
                        'hash' => $m[1],
                        'actor' => trim($m[2]),
                        'action' => trim($m[4]),
                    ];
                }
                break;
            }
        }
    }

    return $latestPush;
}

/**
 * Detect the project's primary stack/framework based on directory markers.
 *
 * @return array{stack: string, is_utility: bool, accent: string}
 */
function detectProjectStack(string $dirName, string $projectPath): array
{
    $lower = strtolower($dirName);
    if ($lower === 'adminer' || is_file($projectPath . '/adminer.php')) {
        return ['stack' => 'Database tool', 'is_utility' => true, 'accent' => '#6E6E73'];
    }

    if (is_file($projectPath . '/wp-config.php') || is_dir($projectPath . '/wp-includes')) {
        return ['stack' => 'WordPress', 'is_utility' => false, 'accent' => '#0071E3'];
    }

    foreach (['astro.config.mjs', 'astro.config.ts', 'astro.config.js', 'astro.config.cjs'] as $cfg) {
        if (is_file($projectPath . '/' . $cfg)) {
            return ['stack' => 'Astro', 'is_utility' => false, 'accent' => '#FF5D01'];
        }
    }

    foreach (['next.config.mjs', 'next.config.ts', 'next.config.js'] as $cfg) {
        if (is_file($projectPath . '/' . $cfg)) {
            return ['stack' => 'Next.js', 'is_utility' => false, 'accent' => '#1D1D1F'];
        }
    }

    if (is_file($projectPath . '/artisan')) {
        return ['stack' => 'Laravel', 'is_utility' => false, 'accent' => '#FF2D20'];
    }

    if (is_file($projectPath . '/composer.json')) {
        return ['stack' => 'PHP', 'is_utility' => false, 'accent' => '#5856D6'];
    }

    if (is_file($projectPath . '/package.json')) {
        $pkgRaw = @file_get_contents($projectPath . '/package.json');
        if (is_string($pkgRaw)) {
            $pkg = json_decode($pkgRaw, true);
            if (is_array($pkg)) {
                $deps = array_merge($pkg['dependencies'] ?? [], $pkg['devDependencies'] ?? []);
                if (isset($deps['astro'])) {
                    return ['stack' => 'Astro', 'is_utility' => false, 'accent' => '#FF5D01'];
                }
                if (isset($deps['next'])) {
                    return ['stack' => 'Next.js', 'is_utility' => false, 'accent' => '#1D1D1F'];
                }
                if (isset($deps['vue'])) {
                    return ['stack' => 'Vue', 'is_utility' => false, 'accent' => '#34C759'];
                }
                if (isset($deps['svelte'])) {
                    return ['stack' => 'Svelte', 'is_utility' => false, 'accent' => '#FF3E00'];
                }
                if (isset($deps['react'])) {
                    return ['stack' => 'React', 'is_utility' => false, 'accent' => '#0A84FF'];
                }
                if (isset($deps['vite'])) {
                    return ['stack' => 'Vite', 'is_utility' => false, 'accent' => '#AF52DE'];
                }
            }
        }
        return ['stack' => 'Node.js', 'is_utility' => false, 'accent' => '#30D158'];
    }

    if (is_file($projectPath . '/index.php')) {
        return ['stack' => 'PHP', 'is_utility' => false, 'accent' => '#5856D6'];
    }

    if (is_file($projectPath . '/index.html')) {
        return ['stack' => 'Static HTML', 'is_utility' => false, 'accent' => '#FF9500'];
    }

    return ['stack' => 'Directory', 'is_utility' => false, 'accent' => '#8E8E93'];
}

/**
 * Inspect git repository metadata & last push details for a project.
 *
 * @return array<string, mixed>|null
 */
function inspectGitRepo(string $projectPath): ?array
{
    $gitDir = resolveGitDir($projectPath);
    if ($gitDir === null) {
        return null;
    }

    $branchRes = runGit($projectPath, ['rev-parse', '--abbrev-ref', 'HEAD']);
    $currentBranch = $branchRes['ok'] && $branchRes['out'] !== '' ? $branchRes['out'] : 'detached';

    $remoteRes = runGit($projectPath, ['remote', 'get-url', 'origin']);
    if (!$remoteRes['ok'] || $remoteRes['out'] === '') {
        $remotesList = runGit($projectPath, ['remote']);
        $firstRemote = $remotesList['ok'] ? trim(explode("\n", $remotesList['out'])[0] ?? '') : '';
        if ($firstRemote !== '') {
            $remoteRes = runGit($projectPath, ['remote', 'get-url', $firstRemote]);
        }
    }
    $remoteRawUrl = $remoteRes['ok'] ? $remoteRes['out'] : '';
    $remoteWebUrl = normalizeRemoteWebUrl($remoteRawUrl);

    $upstreamRes = runGit($projectPath, ['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
    $upstreamBranch = $upstreamRes['ok'] && $upstreamRes['out'] !== '' ? $upstreamRes['out'] : null;

    $ahead = 0;
    $behind = 0;
    if ($upstreamBranch !== null) {
        $abRes = runGit($projectPath, ['rev-list', '--left-right', '--count', 'HEAD...' . $upstreamBranch]);
        if ($abRes['ok'] && preg_match('/^(\d+)\s+(\d+)$/', $abRes['out'], $m)) {
            $ahead = (int)$m[1];
            $behind = (int)$m[2];
        }
    }

    $statusRes = runGit($projectPath, ['status', '--porcelain', '--untracked-files=normal']);
    $dirtyCount = 0;
    $dirtyFiles = [];
    if ($statusRes['ok'] && $statusRes['out'] !== '') {
        $lines = explode("\n", $statusRes['out']);
        $dirtyCount = count($lines);
        foreach (array_slice($lines, 0, 8) as $l) {
            $dirtyFiles[] = trim($l);
        }
    }

    $localPush = findLastLocalPushEvent($gitDir);

    $remoteRefRes = runGit($projectPath, [
        'for-each-ref',
        '--sort=-committerdate',
        '--count=1',
        "--format=%(refname:short)\x1f%(objectname:short)\x1f%(objectname)\x1f%(authorname)\x1f%(committerdate:unix)\x1f%(subject)",
        'refs/remotes/',
    ]);

    $latestRemote = null;
    if ($remoteRefRes['ok'] && $remoteRefRes['out'] !== '') {
        $parts = explode("\x1f", $remoteRefRes['out']);
        if (count($parts) >= 6) {
            $latestRemote = [
                'branch' => $parts[0],
                'short_hash' => $parts[1],
                'hash' => $parts[2],
                'author' => $parts[3],
                'timestamp' => (int)$parts[4],
                'subject' => $parts[5],
            ];
        }
    }

    $headRes = runGit($projectPath, [
        'log',
        '-1',
        '--format=%h%x1f%H%x1f%an%x1f%ct%x1f%s',
    ]);
    $headCommit = null;
    if ($headRes['ok'] && $headRes['out'] !== '') {
        $parts = explode("\x1f", $headRes['out']);
        if (count($parts) >= 5) {
            $headCommit = [
                'short_hash' => $parts[0],
                'hash' => $parts[1],
                'author' => $parts[2],
                'timestamp' => (int)$parts[3],
                'subject' => $parts[4],
            ];
        }
    }

    $pushKind = 'local';
    $pushInfo = null;

    if ($localPush !== null && ($latestRemote === null || $localPush['timestamp'] >= $latestRemote['timestamp'] - 5)) {
        $commitMeta = runGit($projectPath, [
            'show',
            '-s',
            '--format=%h%x1f%an%x1f%s',
            $localPush['hash'],
        ]);
        $shortHash = substr($localPush['hash'], 0, 7);
        $author = $localPush['actor'];
        $subject = '';
        if ($commitMeta['ok'] && $commitMeta['out'] !== '') {
            $p = explode("\x1f", $commitMeta['out']);
            if (count($p) >= 3) {
                $shortHash = $p[0];
                $author = $p[1];
                $subject = $p[2];
            }
        }
        $pushKind = 'pushed';
        $pushInfo = [
            'timestamp' => $localPush['timestamp'],
            'branch' => $localPush['branch'],
            'short_hash' => $shortHash,
            'hash' => $localPush['hash'],
            'author' => $author,
            'subject' => $subject,
            'label' => 'Pushed',
        ];
    } elseif ($latestRemote !== null) {
        $pushKind = 'remote_sync';
        $pushInfo = [
            'timestamp' => $latestRemote['timestamp'],
            'branch' => $latestRemote['branch'],
            'short_hash' => $latestRemote['short_hash'],
            'hash' => $latestRemote['hash'],
            'author' => $latestRemote['author'],
            'subject' => $latestRemote['subject'],
            'label' => 'Synced from remote',
        ];
    } elseif ($headCommit !== null) {
        $pushKind = 'local';
        $pushInfo = [
            'timestamp' => $headCommit['timestamp'],
            'branch' => $currentBranch,
            'short_hash' => $headCommit['short_hash'],
            'hash' => $headCommit['hash'],
            'author' => $headCommit['author'],
            'subject' => $headCommit['subject'],
            'label' => 'Local commit',
        ];
    }

    $logTarget = $upstreamBranch ?? 'HEAD';
    $recentRes = runGit($projectPath, [
        'log',
        '-n',
        '6',
        '--format=%h%x1f%H%x1f%an%x1f%ct%x1f%s',
        $logTarget,
    ]);
    $recentCommits = [];
    if ($recentRes['ok'] && $recentRes['out'] !== '') {
        foreach (explode("\n", $recentRes['out']) as $line) {
            $p = explode("\x1f", $line);
            if (count($p) >= 5) {
                $recentCommits[] = [
                    'short_hash' => $p[0],
                    'hash' => $p[1],
                    'author' => $p[2],
                    'timestamp' => (int)$p[3],
                    'subject' => $p[4],
                ];
            }
        }
    }

    $syncState = 'synced';
    if ($remoteRawUrl === '') {
        $syncState = 'no_remote';
    } elseif ($ahead > 0 && $behind > 0) {
        $syncState = 'diverged';
    } elseif ($ahead > 0) {
        $syncState = 'ahead';
    } elseif ($behind > 0) {
        $syncState = 'behind';
    } elseif ($dirtyCount > 0) {
        $syncState = 'dirty';
    }

    return [
        'branch' => $currentBranch,
        'upstream' => $upstreamBranch,
        'remote_url' => $remoteRawUrl,
        'remote_web_url' => $remoteWebUrl,
        'ahead' => $ahead,
        'behind' => $behind,
        'dirty_count' => $dirtyCount,
        'dirty_files' => $dirtyFiles,
        'sync_state' => $syncState,
        'push_kind' => $pushKind,
        'last_push' => $pushInfo,
        'last_local_push_event' => $localPush,
        'recent_commits' => $recentCommits,
    ];
}

/**
 * Scan the workspace root and assemble project records.
 *
 * @return array<string, mixed>
 */
function scanWorkspace(string $workspaceRoot): array
{
    $vhosts = discoverNginxVhosts($workspaceRoot);
    $entries = @scandir($workspaceRoot);
    $projects = [];
    $utilities = [];

    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $fullPath = $workspaceRoot . '/' . $entry;
            if (!is_dir($fullPath)) {
                continue;
            }

            $stackInfo = detectProjectStack($entry, $fullPath);
            $git = inspectGitRepo($fullPath);
            $mtime = @filemtime($fullPath) ?: 0;

            $hasCustomVhost = isset($vhosts[$entry]);
            $url = $hasCustomVhost ? $vhosts[$entry] : '/' . rawurlencode($entry) . '/';
            $displayUrl = $hasCustomVhost
                ? preg_replace('#^https?://#', '', rtrim($vhosts[$entry], '/'))
                : '/' . $entry . '/';

            $lastActivityTs = $git !== null && isset($git['last_push']['timestamp'])
                ? (int)$git['last_push']['timestamp']
                : $mtime;

            $item = [
                'name' => $entry,
                'path' => $fullPath,
                'url' => $url,
                'display_url' => $displayUrl,
                'has_vhost' => $hasCustomVhost,
                'stack' => $stackInfo['stack'],
                'accent' => $stackInfo['accent'],
                'is_utility' => $stackInfo['is_utility'],
                'mtime' => $mtime,
                'last_activity_ts' => $lastActivityTs,
                'has_git' => $git !== null,
                'git' => $git,
            ];

            if ($stackInfo['is_utility']) {
                $utilities[] = $item;
            }
            $projects[] = $item;
        }
    }

    usort($projects, static function (array $a, array $b): int {
        if ($a['is_utility'] !== $b['is_utility']) {
            return $a['is_utility'] <=> $b['is_utility'];
        }
        if ($a['has_git'] !== $b['has_git']) {
            return $b['has_git'] <=> $a['has_git'];
        }
        return $b['last_activity_ts'] <=> $a['last_activity_ts'];
    });

    $gitCount = 0;
    $needsAttentionCount = 0;
    $vhostCount = 0;
    foreach ($projects as $p) {
        if ($p['has_git']) {
            $gitCount++;
            $st = $p['git']['sync_state'] ?? '';
            if (in_array($st, ['ahead', 'diverged', 'dirty', 'behind'], true)) {
                $needsAttentionCount++;
            }
        }
        if ($p['has_vhost']) {
            $vhostCount++;
        }
    }

    return [
        'root' => $workspaceRoot,
        'host' => $_SERVER['HTTP_HOST'] ?? 'localhost',
        'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
        'generated_at' => time(),
        'counts' => [
            'total' => count($projects),
            'git' => $gitCount,
            'attention' => $needsAttentionCount,
            'vhosts' => $vhostCount,
        ],
        'utilities' => $utilities,
        'projects' => $projects,
    ];
}

$workspace = scanWorkspace(WORKSPACE_ROOT);

if (isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($workspace, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$initialJson = json_encode(
    $workspace,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>localhost — Workspace</title>
<style>
  :root {
    color-scheme: light dark;
    --bg: #F5F5F7;
    --bg-elevated: #FFFFFF;
    --bg-subtle: rgba(118, 118, 128, 0.08);
    --glass-nav: rgba(245, 245, 247, 0.72);
    --glass-sheet: rgba(255, 255, 255, 0.82);
    --glass-edge: rgba(255, 255, 255, 0.72);
    --glass-border: rgba(0, 0, 0, 0.08);
    --ink: #1D1D1F;
    --ink-secondary: #515154;
    --ink-tertiary: #86868B;
    --accent: #0071E3;
    --accent-hover: #0077ED;
    --accent-soft: rgba(0, 113, 227, 0.11);
    --green: #248A3D;
    --green-soft: rgba(52, 199, 89, 0.14);
    --amber: #B25000;
    --amber-soft: rgba(255, 149, 0, 0.14);
    --gray-soft: rgba(142, 142, 147, 0.14);
    --shadow-card: 0 1px 2px rgba(0, 0, 0, 0.04), 0 6px 20px rgba(0, 0, 0, 0.035);
    --shadow-card-hover: 0 4px 12px rgba(0, 0, 0, 0.06), 0 14px 32px rgba(0, 0, 0, 0.06);
    --shadow-sheet: -12px 0 48px rgba(0, 0, 0, 0.14), 0 0 0 1px rgba(0, 0, 0, 0.06);
    --shadow-pill: 0 1px 3px rgba(0, 0, 0, 0.1), 0 1px 1px rgba(0, 0, 0, 0.05);
    --scrim: rgba(0, 0, 0, 0.24);
    --font-sans: -apple-system, BlinkMacSystemFont, "SF Pro Display", "SF Pro Text", "Helvetica Neue", system-ui, sans-serif;
    --font-mono: "SF Mono", ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    --radius-card: 18px;
    --radius-control: 11px;
  }

  [data-theme="dark"] {
    color-scheme: dark;
    --bg: #000000;
    --bg-elevated: #1C1C1E;
    --bg-subtle: rgba(118, 118, 128, 0.22);
    --glass-nav: rgba(20, 20, 22, 0.72);
    --glass-sheet: rgba(28, 28, 30, 0.84);
    --glass-edge: rgba(255, 255, 255, 0.14);
    --glass-border: rgba(255, 255, 255, 0.1);
    --ink: #F5F5F7;
    --ink-secondary: #A1A1A6;
    --ink-tertiary: #6E6E73;
    --accent: #0A84FF;
    --accent-hover: #409CFF;
    --accent-soft: rgba(10, 132, 255, 0.18);
    --green: #30D158;
    --green-soft: rgba(48, 209, 88, 0.16);
    --amber: #FF9F0A;
    --amber-soft: rgba(255, 159, 10, 0.18);
    --gray-soft: rgba(142, 142, 147, 0.2);
    --shadow-card: 0 1px 2px rgba(0, 0, 0, 0.35), 0 8px 24px rgba(0, 0, 0, 0.28);
    --shadow-card-hover: 0 6px 18px rgba(0, 0, 0, 0.45), 0 16px 36px rgba(0, 0, 0, 0.36);
    --shadow-sheet: -16px 0 56px rgba(0, 0, 0, 0.55), 0 0 0 1px rgba(255, 255, 255, 0.1);
    --shadow-pill: 0 1px 4px rgba(0, 0, 0, 0.4);
    --scrim: rgba(0, 0, 0, 0.52);
  }

  * {
    box-sizing: border-box;
    -webkit-tap-highlight-color: transparent;
  }

  html {
    font: 100%/1.47 var(--font-sans);
    font-optical-sizing: auto;
    background: var(--bg);
    color: var(--ink);
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
  }

  body {
    margin: 0;
    min-height: 100vh;
    background: var(--bg);
    color: var(--ink);
    transition: background-color 280ms ease, color 280ms ease;
    overflow-x: hidden;
  }

  a {
    color: inherit;
    text-decoration: none;
  }

  button, input, select {
    font-family: inherit;
    font-size: inherit;
    color: inherit;
  }

  :focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 2px;
  }

  /* Translucent floating navigation chrome (§12) */
  .nav-chrome {
    position: sticky;
    top: 0;
    z-index: 40;
    background: var(--glass-nav);
    backdrop-filter: blur(24px) saturate(180%);
    -webkit-backdrop-filter: blur(24px) saturate(180%);
    border-bottom: 1px solid var(--glass-border);
    transition: background-color 280ms ease, border-color 280ms ease;
  }

  .nav-chrome::after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    bottom: -16px;
    height: 16px;
    pointer-events: none;
    background: linear-gradient(to bottom, var(--bg), transparent);
    opacity: 0.55;
  }

  .nav-inner {
    max-width: 1140px;
    margin: 0 auto;
    padding: 12px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
  }

  .brand {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }

  .brand-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: var(--green);
    box-shadow: 0 0 0 3px var(--green-soft);
    flex-shrink: 0;
  }

  .brand-title {
    font-size: 1rem;
    font-weight: 600;
    letter-spacing: -0.015em;
    white-space: nowrap;
  }

  .brand-path {
    font-family: var(--font-mono);
    font-size: 0.78rem;
    color: var(--ink-tertiary);
    letter-spacing: 0.01em;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .nav-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
  }

  /* Tactile pressable buttons (§1: feedback on pointer-down) */
  .pill-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    height: 34px;
    padding: 0 13px;
    border-radius: 999px;
    border: 1px solid var(--glass-border);
    background: var(--bg-elevated);
    color: var(--ink);
    font-size: 0.84rem;
    font-weight: 500;
    letter-spacing: -0.005em;
    cursor: pointer;
    user-select: none;
    touch-action: manipulation;
    transition: transform 100ms cubic-bezier(0.2, 0.8, 0.2, 1), background-color 140ms ease, border-color 140ms ease;
  }

  .pill-btn:hover {
    border-color: rgba(128, 128, 128, 0.28);
  }

  .pill-btn:active,
  .pill-btn.is-pressed {
    transform: scale(0.95);
  }

  .pill-btn-icon {
    width: 34px;
    padding: 0;
  }

  .pill-btn-accent {
    background: var(--accent);
    border-color: transparent;
    color: #FFFFFF;
  }

  .pill-btn-accent:hover {
    background: var(--accent-hover);
    border-color: transparent;
  }

  .pill-btn svg {
    width: 15px;
    height: 15px;
    flex-shrink: 0;
  }

  .pill-btn.is-loading svg {
    animation: spin 680ms linear infinite;
  }

  @keyframes spin {
    to { transform: rotate(360deg); }
  }

  /* Main stage (scales subtly back when inspector sheet opens on mobile/tablet) */
  .stage {
    max-width: 1140px;
    margin: 0 auto;
    padding: 36px 24px 80px;
    transform-origin: center top;
  }

  /* Hero heading with optical sizing & size-specific tracking (§15) */
  .hero {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px 24px;
    margin-bottom: 26px;
  }

  .hero h1 {
    margin: 0;
    font-size: clamp(1.9rem, 3.6vw, 2.55rem);
    font-weight: 700;
    line-height: 1.08;
    letter-spacing: -0.028em;
  }

  .hero-sub {
    margin: 8px 0 0;
    font-size: 0.96rem;
    color: var(--ink-secondary);
    letter-spacing: -0.005em;
  }

  .hero-sub strong {
    color: var(--ink);
    font-weight: 600;
  }

  .view-toggle {
    display: inline-flex;
    align-items: center;
    padding: 3px;
    border-radius: 10px;
    background: var(--bg-subtle);
    position: relative;
  }

  .view-toggle button {
    position: relative;
    z-index: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 28px;
    border: 0;
    border-radius: 7px;
    background: transparent;
    color: var(--ink-secondary);
    cursor: pointer;
    transition: color 140ms ease, transform 90ms ease;
  }

  .view-toggle button:active {
    transform: scale(0.92);
  }

  .view-toggle button[aria-pressed="true"] {
    color: var(--ink);
  }

  .view-toggle svg {
    width: 15px;
    height: 15px;
  }

  .view-thumb {
    position: absolute;
    top: 3px;
    left: 3px;
    width: 34px;
    height: 28px;
    border-radius: 7px;
    background: var(--bg-elevated);
    box-shadow: var(--shadow-pill);
    pointer-events: none;
  }

  /* Controls bar */
  .controls {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 24px;
  }

  .search-field {
    position: relative;
    flex: 1 1 260px;
    max-width: 380px;
  }

  .search-field svg {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    width: 15px;
    height: 15px;
    color: var(--ink-tertiary);
    pointer-events: none;
  }

  .search-field input {
    width: 100%;
    height: 38px;
    padding: 0 36px 0 36px;
    border: 1px solid transparent;
    border-radius: var(--radius-control);
    background: var(--bg-subtle);
    font-size: 0.9rem;
    letter-spacing: -0.005em;
    transition: background-color 160ms ease, border-color 160ms ease, box-shadow 160ms ease;
  }

  .search-field input::placeholder {
    color: var(--ink-tertiary);
  }

  .search-field input:focus {
    outline: none;
    background: var(--bg-elevated);
    border-color: var(--accent);
    box-shadow: 0 0 0 3.5px var(--accent-soft);
  }

  .kbd-slash {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    font-family: var(--font-mono);
    font-size: 0.72rem;
    color: var(--ink-tertiary);
    padding: 1px 6px;
    border-radius: 5px;
    border: 1px solid var(--glass-border);
    background: var(--bg-elevated);
    pointer-events: none;
  }

  .controls-right {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
  }

  /* Spring-animated segmented control (§4) */
  .segmented {
    position: relative;
    display: inline-flex;
    align-items: center;
    padding: 3px;
    border-radius: var(--radius-control);
    background: var(--bg-subtle);
    user-select: none;
  }

  .seg-thumb {
    position: absolute;
    top: 3px;
    left: 0;
    height: calc(100% - 6px);
    border-radius: 8px;
    background: var(--bg-elevated);
    box-shadow: var(--shadow-pill);
    pointer-events: none;
    transform-origin: center;
  }

  .seg-btn {
    position: relative;
    z-index: 1;
    height: 32px;
    padding: 0 13px;
    border: 0;
    border-radius: 8px;
    background: transparent;
    color: var(--ink-secondary);
    font-size: 0.84rem;
    font-weight: 500;
    cursor: pointer;
    touch-action: manipulation;
    transition: color 140ms ease, transform 90ms ease;
  }

  .seg-btn:hover {
    color: var(--ink);
  }

  .seg-btn:active {
    transform: scale(0.95);
  }

  .seg-btn[aria-pressed="true"] {
    color: var(--ink);
    font-weight: 600;
  }

  .sort-select {
    height: 38px;
    padding: 0 28px 0 12px;
    border: 1px solid var(--glass-border);
    border-radius: var(--radius-control);
    background: var(--bg-elevated);
    font-size: 0.84rem;
    font-weight: 500;
    cursor: pointer;
  }

  /* Project Grid & List views */
  .projects-container.view-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 18px;
  }

  .projects-container.view-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  /* Spatial Project Card */
  .card {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 16px;
    padding: 20px;
    border-radius: var(--radius-card);
    background: var(--bg-elevated);
    border: 1px solid var(--glass-border);
    box-shadow: var(--shadow-card);
    cursor: pointer;
    overflow: hidden;
    user-select: none;
    touch-action: manipulation;
    transition: transform 110ms cubic-bezier(0.2, 0.8, 0.2, 1), box-shadow 220ms ease, border-color 180ms ease;
  }

  /* Subtle pointer-tracked specular sheen */
  .card::before {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: radial-gradient(
      360px circle at var(--mx, 50%) var(--my, 0%),
      rgba(255, 255, 255, 0.16),
      transparent 60%
    );
    opacity: 0;
    pointer-events: none;
    transition: opacity 220ms ease;
  }

  [data-theme="dark"] .card::before {
    background: radial-gradient(
      360px circle at var(--mx, 50%) var(--my, 0%),
      rgba(255, 255, 255, 0.07),
      transparent 60%
    );
  }

  .card:hover {
    box-shadow: var(--shadow-card-hover);
    border-color: rgba(128, 128, 128, 0.22);
  }

  .card:hover::before {
    opacity: 1;
  }

  .card:active {
    transform: scale(0.982);
  }

  .card.is-selected {
    border-color: var(--accent);
    box-shadow: 0 0 0 3px var(--accent-soft), var(--shadow-card-hover);
  }

  /* List mode card layout */
  .view-list .card {
    flex-direction: row;
    align-items: center;
    padding: 16px 20px;
    border-radius: 14px;
    gap: 20px;
  }

  .view-list .card-top {
    flex: 0 0 230px;
  }

  .view-list .card-git {
    flex: 1 1 auto;
    min-width: 0;
  }

  .view-list .card-foot {
    flex: 0 0 auto;
    padding-top: 0;
    border-top: 0;
  }

  .card-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
  }

  .proj-identity {
    min-width: 0;
  }

  .proj-title-row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }

  .stack-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    flex-shrink: 0;
  }

  .proj-name {
    margin: 0;
    font-size: 1.06rem;
    font-weight: 600;
    letter-spacing: -0.016em;
    line-height: 1.25;
  }

  .proj-meta {
    margin-top: 4px;
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    font-size: 0.78rem;
    color: var(--ink-tertiary);
  }

  .proj-url-code {
    font-family: var(--font-mono);
    font-size: 0.75rem;
    color: var(--ink-secondary);
  }

  .status-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 600;
    letter-spacing: 0.005em;
    white-space: nowrap;
    flex-shrink: 0;
  }

  .status-pill::before {
    content: "";
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
  }

  .status-synced {
    color: var(--green);
    background: var(--green-soft);
  }

  .status-attention {
    color: var(--amber);
    background: var(--amber-soft);
  }

  .status-none {
    color: var(--ink-secondary);
    background: var(--gray-soft);
  }

  /* Git push panel inside card */
  .card-git {
    padding: 12px 13px;
    border-radius: 12px;
    background: var(--bg-subtle);
  }

  .view-list .card-git {
    background: transparent;
    padding: 0;
  }

  .git-chips {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 6px;
  }

  .sha-chip {
    font-family: var(--font-mono);
    font-size: 0.74rem;
    font-weight: 500;
    color: var(--accent);
    background: var(--accent-soft);
    padding: 2px 7px;
    border-radius: 6px;
  }

  .branch-chip {
    font-family: var(--font-mono);
    font-size: 0.74rem;
    color: var(--ink-secondary);
    background: var(--bg-elevated);
    border: 1px solid var(--glass-border);
    padding: 1px 7px;
    border-radius: 6px;
    max-width: 210px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .commit-subject {
    margin: 0;
    font-size: 0.87rem;
    font-weight: 500;
    color: var(--ink);
    line-height: 1.38;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }

  .view-list .commit-subject {
    -webkit-line-clamp: 1;
  }

  .push-byline {
    margin-top: 6px;
    font-size: 0.78rem;
    color: var(--ink-secondary);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    flex-wrap: wrap;
  }

  .push-byline strong {
    color: var(--ink);
    font-weight: 500;
  }

  .no-git-box {
    font-size: 0.84rem;
    color: var(--ink-secondary);
  }

  .no-git-box small {
    display: block;
    margin-top: 3px;
    font-size: 0.77rem;
    color: var(--ink-tertiary);
  }

  /* Card footer */
  .card-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding-top: 12px;
    border-top: 1px solid var(--glass-border);
  }

  .card-hint {
    font-size: 0.77rem;
    color: var(--ink-tertiary);
  }

  .card-actions {
    display: flex;
    align-items: center;
    gap: 7px;
  }

  .btn-xs {
    height: 30px;
    padding: 0 12px;
    font-size: 0.8rem;
  }

  /* Translucent Draggable Inspector Sheet (§2, §3, §4, §5, §6, §7, §9, §12) */
  .sheet-scrim {
    position: fixed;
    inset: 0;
    z-index: 80;
    background: var(--scrim);
    opacity: 0;
    pointer-events: none;
  }

  .sheet-scrim.is-open {
    pointer-events: auto;
  }

  .inspector-sheet {
    position: fixed;
    top: 12px;
    right: 12px;
    bottom: 12px;
    width: min(460px, calc(100vw - 24px));
    z-index: 90;
    display: flex;
    flex-direction: column;
    border-radius: 22px;
    background: var(--glass-sheet);
    backdrop-filter: blur(32px) saturate(190%);
    -webkit-backdrop-filter: blur(32px) saturate(190%);
    border: 1px solid var(--glass-edge);
    box-shadow: var(--shadow-sheet);
    overflow: hidden;
    visibility: hidden;
    touch-action: pan-y;
  }

  .inspector-sheet.is-visible {
    visibility: visible;
  }

  .sheet-grab-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 18px 20px 14px;
    border-bottom: 1px solid var(--glass-border);
    cursor: grab;
    user-select: none;
    touch-action: none;
  }

  .sheet-grab-header:active {
    cursor: grabbing;
  }

  .sheet-handle-pill {
    display: none;
    width: 38px;
    height: 5px;
    border-radius: 999px;
    background: rgba(128, 128, 128, 0.35);
    margin: 0 auto 10px;
  }

  .sheet-title-wrap h2 {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 700;
    letter-spacing: -0.02em;
    line-height: 1.2;
  }

  .sheet-title-wrap p {
    margin: 3px 0 0;
    font-family: var(--font-mono);
    font-size: 0.78rem;
    color: var(--ink-secondary);
  }

  .sheet-close {
    width: 30px;
    height: 30px;
    border-radius: 50%;
    border: 0;
    background: var(--bg-subtle);
    color: var(--ink-secondary);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    flex-shrink: 0;
    transition: transform 90ms ease, background-color 140ms ease, color 140ms ease;
  }

  .sheet-close:hover {
    color: var(--ink);
    background: rgba(128, 128, 128, 0.22);
  }

  .sheet-close:active {
    transform: scale(0.9);
  }

  .sheet-body {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 18px 20px 24px;
    display: flex;
    flex-direction: column;
    gap: 18px;
  }

  .sheet-actions-row {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
  }

  .sheet-actions-row .pill-btn {
    flex: 1 1 auto;
    height: 38px;
  }

  .sheet-section {
    padding: 14px 15px;
    border-radius: 14px;
    background: var(--bg-elevated);
    border: 1px solid var(--glass-border);
  }

  .sheet-section h3 {
    margin: 0 0 10px;
    font-size: 0.82rem;
    font-weight: 600;
    color: var(--ink-secondary);
    letter-spacing: -0.005em;
  }

  .kv-grid {
    margin: 0;
    display: grid;
    grid-template-columns: 108px 1fr;
    gap: 8px 12px;
    font-size: 0.84rem;
    align-items: baseline;
  }

  .kv-grid dt {
    color: var(--ink-tertiary);
  }

  .kv-grid dd {
    margin: 0;
    color: var(--ink);
    word-break: break-word;
  }

  .kv-grid dd.mono {
    font-family: var(--font-mono);
    font-size: 0.78rem;
  }

  .copy-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 10px;
    border-radius: 9px;
    background: var(--bg-subtle);
    font-family: var(--font-mono);
    font-size: 0.76rem;
    color: var(--ink);
  }

  .copy-row span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .copy-btn {
    border: 0;
    background: var(--bg-elevated);
    color: var(--accent);
    font-family: var(--font-sans);
    font-size: 0.76rem;
    font-weight: 600;
    padding: 4px 10px;
    border-radius: 6px;
    cursor: pointer;
    flex-shrink: 0;
    box-shadow: var(--shadow-pill);
    transition: transform 90ms ease;
  }

  .copy-btn:active {
    transform: scale(0.93);
  }

  .timeline {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .timeline li {
    position: relative;
    padding-left: 16px;
  }

  .timeline li::before {
    content: "";
    position: absolute;
    left: 0;
    top: 7px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--accent);
  }

  .timeline li:not(:last-child)::after {
    content: "";
    position: absolute;
    left: 3px;
    top: 17px;
    bottom: -14px;
    width: 1px;
    background: var(--glass-border);
  }

  .tl-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 2px;
  }

  .tl-sha {
    font-family: var(--font-mono);
    font-size: 0.75rem;
    font-weight: 500;
    color: var(--accent);
  }

  .tl-sha:hover {
    text-decoration: underline;
  }

  .tl-date {
    font-size: 0.75rem;
    color: var(--ink-tertiary);
  }

  .tl-msg {
    font-size: 0.85rem;
    color: var(--ink);
    line-height: 1.38;
  }

  .tl-author {
    margin-top: 2px;
    font-size: 0.75rem;
    color: var(--ink-secondary);
  }

  .dirty-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 5px;
    font-family: var(--font-mono);
    font-size: 0.75rem;
    color: var(--amber);
  }

  /* Toast notification (spring-materialized) */
  .toast {
    position: fixed;
    left: 50%;
    bottom: 26px;
    z-index: 120;
    padding: 9px 16px;
    border-radius: 999px;
    background: var(--ink);
    color: var(--bg);
    font-size: 0.84rem;
    font-weight: 500;
    box-shadow: 0 8px 28px rgba(0, 0, 0, 0.22);
    pointer-events: none;
    opacity: 0;
    transform: translate(-50%, 16px) scale(0.94);
    transition: opacity 180ms ease, transform 240ms cubic-bezier(0.2, 0.9, 0.2, 1);
  }

  .toast.is-shown {
    opacity: 1;
    transform: translate(-50%, 0) scale(1);
  }

  .empty-state {
    grid-column: 1 / -1;
    padding: 56px 24px;
    text-align: center;
    border-radius: var(--radius-card);
    background: var(--bg-elevated);
    border: 1px solid var(--glass-border);
    color: var(--ink-secondary);
  }

  .foot {
    margin-top: 28px;
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px 16px;
    font-size: 0.8rem;
    color: var(--ink-tertiary);
  }

  .foot code {
    font-family: var(--font-mono);
    font-size: 0.76rem;
    color: var(--ink-secondary);
  }

  /* Mobile bottom-sheet layout */
  @media (max-width: 760px) {
    .nav-inner {
      padding: 10px 16px;
    }

    .brand-path {
      display: none;
    }

    .stage {
      padding: 24px 16px 64px;
    }

    .view-list .card {
      flex-direction: column;
      align-items: stretch;
    }

    .view-list .card-top {
      flex: none;
    }

    .inspector-sheet {
      top: auto;
      left: 8px;
      right: 8px;
      bottom: 8px;
      width: auto;
      height: min(82vh, 640px);
      border-radius: 24px;
    }

    .sheet-grab-header {
      flex-direction: column;
      align-items: stretch;
      padding-top: 10px;
    }

    .sheet-handle-pill {
      display: block;
    }

    .sheet-head-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
    }
  }

  /* Accessibility: reduced motion, reduced transparency, high contrast (§14) */
  @media (prefers-reduced-motion: reduce) {
    *, *::before, *::after {
      animation-duration: 0.01ms !important;
      transition-duration: 120ms !important;
    }
    .card::before {
      display: none;
    }
    .card:active, .pill-btn:active {
      transform: none;
    }
  }

  @media (prefers-reduced-transparency: reduce) {
    .nav-chrome,
    .inspector-sheet {
      backdrop-filter: none;
      -webkit-backdrop-filter: none;
      background: var(--bg-elevated);
    }
  }

  @media (prefers-contrast: more) {
    :root {
      --glass-border: rgba(0, 0, 0, 0.32);
    }
    [data-theme="dark"] {
      --glass-border: rgba(255, 255, 255, 0.36);
    }
  }
</style>
</head>
<body>
  <header class="nav-chrome">
    <div class="nav-inner">
      <div class="brand">
        <span class="brand-dot" aria-hidden="true"></span>
        <span class="brand-title"><?= htmlspecialchars($workspace['host'], ENT_QUOTES, 'UTF-8') ?></span>
        <span class="brand-path"><?= htmlspecialchars($workspace['root'], ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <div class="nav-actions" id="nav-actions">
        <button type="button" class="pill-btn pill-btn-icon" id="theme-btn" title="Switch appearance" aria-label="Switch light or dark appearance">
          <svg id="theme-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="4"/>
            <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>
          </svg>
        </button>
        <button type="button" class="pill-btn" id="refresh-btn" title="Rescan projects and Git push logs (R)">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 12a9 9 0 1 1-2.64-6.36"/>
            <polyline points="21 3 21 9 15 9"/>
          </svg>
          Refresh
        </button>
      </div>
    </div>
  </header>

  <main class="stage" id="stage">
    <section class="hero">
      <div>
        <h1>Projects</h1>
        <p class="hero-sub" id="summary-line"></p>
      </div>
      <div class="view-toggle" id="view-toggle" role="group" aria-label="Layout view">
        <div class="view-thumb" id="view-thumb" aria-hidden="true"></div>
        <button type="button" data-view="grid" aria-pressed="true" title="Grid view" aria-label="Grid view">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <rect x="3" y="3" width="7" height="7" rx="1.5"/>
            <rect x="14" y="3" width="7" height="7" rx="1.5"/>
            <rect x="3" y="14" width="7" height="7" rx="1.5"/>
            <rect x="14" y="14" width="7" height="7" rx="1.5"/>
          </svg>
        </button>
        <button type="button" data-view="list" aria-pressed="false" title="List view" aria-label="List view">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="4" y1="6" x2="20" y2="6"/>
            <line x1="4" y1="12" x2="20" y2="12"/>
            <line x1="4" y1="18" x2="20" y2="18"/>
          </svg>
        </button>
      </div>
    </section>

    <section class="controls" aria-label="Search, filter, and sort projects">
      <div class="search-field">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"/>
          <line x1="21" y1="21" x2="16.65" y2="16.65"/>
        </svg>
        <input type="search" id="search-input" placeholder="Search projects, branches, commits..." autocomplete="off">
        <span class="kbd-slash" aria-hidden="true">/</span>
      </div>

      <div class="controls-right">
        <div class="segmented" id="filter-segmented" role="group" aria-label="Filter projects">
          <div class="seg-thumb" id="seg-thumb" aria-hidden="true"></div>
          <button type="button" class="seg-btn" data-filter="all" aria-pressed="true">All</button>
          <button type="button" class="seg-btn" data-filter="git" aria-pressed="false">Git repos</button>
          <button type="button" class="seg-btn" data-filter="attention" aria-pressed="false">Unpushed</button>
          <button type="button" class="seg-btn" data-filter="nogit" aria-pressed="false">Local only</button>
        </div>

        <select id="sort-select" class="sort-select" aria-label="Sort projects">
          <option value="push">Last push</option>
          <option value="name">Name</option>
          <option value="modified">Modified</option>
        </select>
      </div>
    </section>

    <section class="projects-container view-grid" id="projects-container" aria-live="polite"></section>

    <footer class="foot">
      <span>New folders added to <code><?= htmlspecialchars($workspace['root'], ENT_QUOTES, 'UTF-8') ?></code> appear automatically. Click any project to inspect push history.</span>
      <span id="meta-stamp"></span>
    </footer>
  </main>

  <div class="sheet-scrim" id="sheet-scrim" aria-hidden="true"></div>
  <aside class="inspector-sheet" id="inspector-sheet" role="dialog" aria-modal="true" aria-labelledby="sheet-title" aria-hidden="true">
    <div class="sheet-grab-header" id="sheet-grab-header">
      <div class="sheet-handle-pill" aria-hidden="true"></div>
      <div class="sheet-head-row" style="display:flex;align-items:center;justify-content:space-between;gap:12px;width:100%;">
        <div class="sheet-title-wrap">
          <h2 id="sheet-title"></h2>
          <p id="sheet-subtitle"></p>
        </div>
        <button type="button" class="sheet-close" id="sheet-close" aria-label="Close inspector">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round">
            <line x1="18" y1="6" x2="6" y2="18"/>
            <line x1="6" y1="6" x2="18" y2="18"/>
          </svg>
        </button>
      </div>
    </div>
    <div class="sheet-body" id="sheet-body"></div>
  </aside>

  <div class="toast" id="toast" role="status" aria-live="polite"></div>

<script>
(function () {
  const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

  /**
   * Apple-style spring solver parameterized by damping ratio (ζ) and response (T in seconds).
   * Always animates from the live presentation value and carries velocity through re-targets.
   */
  class Spring {
    constructor(initialValue = 0, { damping = 1.0, response = 0.34, onUpdate = null, onRest = null } = {}) {
      this.value = initialValue;
      this.target = initialValue;
      this.velocity = 0;
      this.damping = damping;
      this.response = response;
      this.onUpdate = onUpdate;
      this.onRest = onRest;
      this.rafId = null;
      this.lastTime = 0;
    }

    setImmediate(val) {
      this.stop();
      this.value = val;
      this.target = val;
      this.velocity = 0;
      if (this.onUpdate) this.onUpdate(val);
    }

    animateTo(target, { velocity = null, damping = this.damping, response = this.response } = {}) {
      this.target = target;
      this.damping = damping;
      this.response = response;
      if (velocity !== null) {
        this.velocity = velocity;
      }

      if (prefersReducedMotion.matches) {
        this.setImmediate(target);
        if (this.onRest) this.onRest(target);
        return;
      }

      if (this.rafId === null) {
        this.lastTime = performance.now();
        this.rafId = requestAnimationFrame((now) => this.step(now));
      }
    }

    stop() {
      if (this.rafId !== null) {
        cancelAnimationFrame(this.rafId);
        this.rafId = null;
      }
    }

    step(now) {
      const dt = Math.min((now - this.lastTime) / 1000, 0.032);
      this.lastTime = now;

      const omega = (2 * Math.PI) / Math.max(this.response, 0.08);
      const stiffness = omega * omega;
      const dampingCoeff = 2 * this.damping * omega;

      // Sub-step integration for numerical stability on high-refresh displays
      const subSteps = 2;
      const h = dt / subSteps;
      for (let i = 0; i < subSteps; i++) {
        const displacement = this.value - this.target;
        const accel = -stiffness * displacement - dampingCoeff * this.velocity;
        this.velocity += accel * h;
        this.value += this.velocity * h;
      }

      if (this.onUpdate) this.onUpdate(this.value);

      if (Math.abs(this.value - this.target) < 0.35 && Math.abs(this.velocity) < 1.5) {
        this.value = this.target;
        this.velocity = 0;
        this.rafId = null;
        if (this.onUpdate) this.onUpdate(this.value);
        if (this.onRest) this.onRest(this.value);
        return;
      }

      this.rafId = requestAnimationFrame((t) => this.step(t));
    }
  }

  // Apple's exact momentum projection (§6)
  function projectMomentum(velocityPxPerSec, decelerationRate = 0.998) {
    return (velocityPxPerSec / 1000) * decelerationRate / (1 - decelerationRate);
  }

  // Apple's rubber-band resistance past a boundary (§9)
  function rubberband(overshoot, dimension, constant = 0.55) {
    return (overshoot * dimension * constant) / (dimension + constant * Math.abs(overshoot));
  }

  let data = <?= $initialJson ?>;
  let activeFilter = 'all';
  let activeSort = 'push';
  let activeView = localStorage.getItem('localhost-view') === 'list' ? 'list' : 'grid';
  let searchQuery = '';
  let inspectedProjectName = null;

  const containerEl = document.getElementById('projects-container');
  const summaryEl = document.getElementById('summary-line');
  const navActionsEl = document.getElementById('nav-actions');
  const searchEl = document.getElementById('search-input');
  const sortEl = document.getElementById('sort-select');
  const refreshBtn = document.getElementById('refresh-btn');
  const themeBtn = document.getElementById('theme-btn');
  const metaStampEl = document.getElementById('meta-stamp');
  const segContainer = document.getElementById('filter-segmented');
  const segThumb = document.getElementById('seg-thumb');
  const filterButtons = Array.from(segContainer.querySelectorAll('.seg-btn'));
  const viewToggle = document.getElementById('view-toggle');
  const viewThumb = document.getElementById('view-thumb');
  const viewButtons = Array.from(viewToggle.querySelectorAll('button'));
  const sheetEl = document.getElementById('inspector-sheet');
  const scrimEl = document.getElementById('sheet-scrim');
  const sheetGrabHeader = document.getElementById('sheet-grab-header');
  const sheetTitleEl = document.getElementById('sheet-title');
  const sheetSubEl = document.getElementById('sheet-subtitle');
  const sheetBodyEl = document.getElementById('sheet-body');
  const sheetCloseBtn = document.getElementById('sheet-close');
  const toastEl = document.getElementById('toast');

  // Theme initialization (respects OS preference + saves manual toggle)
  function applyTheme(mode) {
    document.documentElement.setAttribute('data-theme', mode);
    const icon = document.getElementById('theme-icon');
    if (mode === 'dark') {
      icon.innerHTML = '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>';
    } else {
      icon.innerHTML = '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>';
    }
  }

  const savedTheme = localStorage.getItem('localhost-theme');
  const systemDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
  applyTheme(savedTheme || (systemDark ? 'dark' : 'light'));

  themeBtn.addEventListener('click', () => {
    const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    localStorage.setItem('localhost-theme', next);
    applyTheme(next);
  });

  // Spring-driven segmented filter thumb (§4)
  const segXSpring = new Spring(3, {
    damping: 0.92,
    response: 0.3,
    onUpdate: (x) => { segThumb.style.transform = 'translate3d(' + x + 'px, 0, 0)'; }
  });
  const segWSpring = new Spring(48, {
    damping: 0.92,
    response: 0.3,
    onUpdate: (w) => { segThumb.style.width = w + 'px'; }
  });

  function positionSegThumb(immediate = false) {
    const activeBtn = filterButtons.find(b => b.dataset.filter === activeFilter) || filterButtons[0];
    if (!activeBtn) return;
    const x = activeBtn.offsetLeft;
    const w = activeBtn.offsetWidth;
    if (immediate) {
      segXSpring.setImmediate(x);
      segWSpring.setImmediate(w);
    } else {
      segXSpring.animateTo(x);
      segWSpring.animateTo(w);
    }
  }

  // Spring-driven view toggle thumb
  const viewXSpring = new Spring(0, {
    damping: 0.95,
    response: 0.28,
    onUpdate: (x) => { viewThumb.style.transform = 'translate3d(' + x + 'px, 0, 0)'; }
  });

  function applyViewMode(mode, immediate = false) {
    activeView = mode;
    localStorage.setItem('localhost-view', mode);
    containerEl.classList.toggle('view-grid', mode === 'grid');
    containerEl.classList.toggle('view-list', mode === 'list');
    viewButtons.forEach(b => b.setAttribute('aria-pressed', String(b.dataset.view === mode)));
    const targetX = mode === 'list' ? 34 : 0;
    if (immediate) {
      viewXSpring.setImmediate(targetX);
    } else {
      viewXSpring.animateTo(targetX);
    }
  }

  let toastTimer = null;
  function showToast(message) {
    toastEl.textContent = message;
    toastEl.classList.add('is-shown');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toastEl.classList.remove('is-shown'), 1900);
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatRelativeTime(unixSeconds) {
    if (!unixSeconds) return 'Unknown date';
    const now = Math.floor(Date.now() / 1000);
    const diff = now - unixSeconds;
    if (diff < 60) return 'just now';
    if (diff < 3600) {
      const m = Math.floor(diff / 60);
      return m + (m === 1 ? ' min ago' : ' mins ago');
    }
    if (diff < 86400) {
      const h = Math.floor(diff / 3600);
      return h + (h === 1 ? ' hr ago' : ' hrs ago');
    }
    if (diff < 86400 * 30) {
      const d = Math.floor(diff / 86400);
      return d + (d === 1 ? ' day ago' : ' days ago');
    }
    return formatExactDate(unixSeconds);
  }

  function formatExactDate(unixSeconds) {
    if (!unixSeconds) return '—';
    const d = new Date(unixSeconds * 1000);
    return d.toLocaleString(undefined, {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit'
    });
  }

  function getStatusBadge(project) {
    if (!project.has_git) {
      return { text: 'No git', cls: 'status-none' };
    }
    const g = project.git;
    if (g.sync_state === 'synced') return { text: 'Synced', cls: 'status-synced' };
    if (g.sync_state === 'ahead') return { text: g.ahead + ' ahead', cls: 'status-attention' };
    if (g.sync_state === 'behind') return { text: g.behind + ' behind', cls: 'status-attention' };
    if (g.sync_state === 'diverged') return { text: g.ahead + ' ahead, ' + g.behind + ' behind', cls: 'status-attention' };
    if (g.sync_state === 'dirty') return { text: g.dirty_count + ' modified', cls: 'status-attention' };
    return { text: 'Local git', cls: 'status-none' };
  }

  function renderHeader() {
    const c = data.counts;
    const bits = [
      '<strong>' + c.total + '</strong> ' + (c.total === 1 ? 'directory' : 'directories'),
      '<strong>' + c.git + '</strong> tracked in Git'
    ];
    if (c.attention > 0) {
      bits.push('<strong>' + c.attention + '</strong> with local changes');
    }
    summaryEl.innerHTML = bits.join(', ');

    navActionsEl.querySelectorAll('[data-utility-btn="true"]').forEach(el => el.remove());
    (data.utilities || []).forEach(u => {
      const a = document.createElement('a');
      a.className = 'pill-btn';
      a.href = u.url;
      a.target = '_blank';
      a.rel = 'noopener';
      a.dataset.utilityBtn = 'true';
      a.textContent = u.name;
      navActionsEl.insertBefore(a, themeBtn);
    });

    metaStampEl.textContent = 'PHP ' + data.php_version + ', scanned ' + formatExactDate(data.generated_at);
  }

  function filterAndSort(projects) {
    const q = searchQuery.trim().toLowerCase();
    let list = projects.filter(p => {
      if (activeFilter === 'git' && !p.has_git) return false;
      if (activeFilter === 'nogit' && p.has_git) return false;
      if (activeFilter === 'attention') {
        if (!p.has_git) return false;
        if (!['ahead', 'behind', 'diverged', 'dirty'].includes(p.git.sync_state)) return false;
      }
      if (q !== '') {
        const hay = [
          p.name,
          p.stack,
          p.display_url,
          p.git ? p.git.branch : '',
          p.git && p.git.last_push ? p.git.last_push.subject : '',
          p.git && p.git.last_push ? p.git.last_push.author : '',
          p.git && p.git.last_push ? p.git.last_push.short_hash : ''
        ].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    return list.slice().sort((a, b) => {
      if (activeSort === 'name') return a.name.localeCompare(b.name);
      if (activeSort === 'modified') return b.mtime - a.mtime;
      if (a.is_utility !== b.is_utility) return (a.is_utility ? 1 : 0) - (b.is_utility ? 1 : 0);
      if (a.has_git !== b.has_git) return (b.has_git ? 1 : 0) - (a.has_git ? 1 : 0);
      return b.last_activity_ts - a.last_activity_ts;
    });
  }

  function renderProjects() {
    const items = filterAndSort(data.projects || []);
    if (items.length === 0) {
      containerEl.innerHTML = `
        <div class="empty-state">
          <strong>No matching projects</strong>
          <p style="margin:6px 0 0;font-size:0.88rem;">Clear your search or switch the filter back to All.</p>
        </div>
      `;
      return;
    }

    containerEl.innerHTML = items.map(p => {
      const badge = getStatusBadge(p);
      const g = p.git;
      const lp = g && g.last_push ? g.last_push : null;
      const isSelected = inspectedProjectName === p.name;

      let gitHtml = '';
      if (p.has_git && lp) {
        gitHtml = `
          <div class="git-chips">
            <span class="sha-chip">${escapeHtml(lp.short_hash)}</span>
            <span class="branch-chip" title="${escapeHtml(lp.branch)}">${escapeHtml(lp.branch)}</span>
          </div>
          <p class="commit-subject" title="${escapeHtml(lp.subject)}">${escapeHtml(lp.subject || '(no commit message)')}</p>
          <div class="push-byline">
            <span title="${escapeHtml(formatExactDate(lp.timestamp))}">${escapeHtml(lp.label)} <strong>${escapeHtml(formatRelativeTime(lp.timestamp))}</strong></span>
            <span>${escapeHtml(lp.author)}</span>
          </div>
        `;
      } else if (p.has_git) {
        gitHtml = `
          <div class="no-git-box">
            Git initialized on <code>${escapeHtml(g.branch)}</code>
            <small>No commits pushed yet</small>
          </div>
        `;
      } else {
        gitHtml = `
          <div class="no-git-box">
            No git repository
            <small>Updated ${escapeHtml(formatExactDate(p.mtime))}</small>
          </div>
        `;
      }

      return `
        <article class="card ${isSelected ? 'is-selected' : ''}" data-project="${escapeHtml(p.name)}" tabindex="0" role="button" aria-label="Inspect ${escapeHtml(p.name)}">
          <div class="card-top">
            <div class="proj-identity">
              <div class="proj-title-row">
                <span class="stack-dot" style="background:${escapeHtml(p.accent)}" aria-hidden="true"></span>
                <h2 class="proj-name">${escapeHtml(p.name)}</h2>
              </div>
              <div class="proj-meta">
                <span>${escapeHtml(p.stack)}</span>
                <span class="proj-url-code">${escapeHtml(p.display_url)}</span>
              </div>
            </div>
            <span class="status-pill ${badge.cls}">${escapeHtml(badge.text)}</span>
          </div>

          <div class="card-git">
            ${gitHtml}
          </div>

          <div class="card-foot">
            <span class="card-hint">${p.has_git ? 'Click for push history' : 'Click for folder details'}</span>
            <div class="card-actions">
              ${p.has_git && g.remote_web_url ? `
                <a class="pill-btn btn-xs" href="${escapeHtml(g.remote_web_url)}" target="_blank" rel="noopener" data-stop-inspect="true">Repo</a>
              ` : ''}
              <a class="pill-btn pill-btn-accent btn-xs" href="${escapeHtml(p.url)}" target="_blank" rel="noopener" data-stop-inspect="true">Open</a>
            </div>
          </div>
        </article>
      `;
    }).join('');
  }

  // Pointer-tracked specular sheen on cards
  containerEl.addEventListener('pointermove', (e) => {
    if (e.pointerType !== 'mouse' || prefersReducedMotion.matches) return;
    const card = e.target.closest('.card');
    if (!card) return;
    const rect = card.getBoundingClientRect();
    card.style.setProperty('--mx', (e.clientX - rect.left) + 'px');
    card.style.setProperty('--my', (e.clientY - rect.top) + 'px');
  });

  // =========================================================================
  // Draggable, Interruptible Spring Inspector Sheet (§2, §3, §4, §5, §6, §9)
  // =========================================================================
  const isMobileSheet = () => window.matchMedia('(max-width: 760px)').matches;
  let sheetIsOpen = false;

  function getClosedOffset() {
    const rect = sheetEl.getBoundingClientRect();
    return isMobileSheet() ? (rect.height || 560) + 40 : (rect.width || 460) + 40;
  }

  function applySheetTransform(offsetPx) {
    const closedOffset = getClosedOffset();
    const progress = Math.max(0, Math.min(1, 1 - offsetPx / Math.max(closedOffset, 1)));

    if (isMobileSheet()) {
      sheetEl.style.transform = 'translate3d(0, ' + offsetPx + 'px, 0)';
    } else {
      sheetEl.style.transform = 'translate3d(' + offsetPx + 'px, 0, 0)';
    }
    scrimEl.style.opacity = String(progress);
  }

  const sheetSpring = new Spring(520, {
    damping: 1.0,
    response: 0.34,
    onUpdate: (val) => applySheetTransform(val),
    onRest: (val) => {
      if (!sheetIsOpen && val >= getClosedOffset() - 2) {
        sheetEl.classList.remove('is-visible');
        sheetEl.setAttribute('aria-hidden', 'true');
        scrimEl.classList.remove('is-open');
      }
    }
  });

  function renderInspectorContent(p) {
    sheetTitleEl.textContent = p.name;
    sheetSubEl.textContent = p.display_url + '  (' + p.stack + ')';

    const g = p.git;
    const lp = g && g.last_push ? g.last_push : null;
    const exactPush = g && g.last_local_push_event ? g.last_local_push_event : null;
    const cdCommand = 'cd ' + p.path;

    let html = `
      <div class="sheet-actions-row">
        <a class="pill-btn pill-btn-accent" href="${escapeHtml(p.url)}" target="_blank" rel="noopener">Open project</a>
        ${p.has_git && g.remote_web_url ? `
          <a class="pill-btn" href="${escapeHtml(g.remote_web_url)}" target="_blank" rel="noopener">Open repository</a>
        ` : ''}
      </div>

      <div class="sheet-section">
        <h3>Local path</h3>
        <div class="copy-row">
          <span title="${escapeHtml(cdCommand)}">${escapeHtml(cdCommand)}</span>
          <button type="button" class="copy-btn" data-copy="${escapeHtml(cdCommand)}">Copy</button>
        </div>
      </div>
    `;

    if (p.has_git) {
      const commitBase = g.remote_web_url && /github\.com|gitlab\.com/i.test(g.remote_web_url)
        ? g.remote_web_url + '/commit/'
        : null;

      html += `
        <div class="sheet-section">
          <h3>Last Git push &amp; sync</h3>
          <dl class="kv-grid">
            <dt>Status</dt>
            <dd>${escapeHtml(getStatusBadge(p).text)}</dd>
            <dt>Branch</dt>
            <dd class="mono">${escapeHtml(g.branch)}${g.upstream ? ' → ' + escapeHtml(g.upstream) : ''}</dd>
            ${lp ? `
              <dt>${escapeHtml(lp.label)}</dt>
              <dd>${escapeHtml(formatExactDate(lp.timestamp))} (${escapeHtml(formatRelativeTime(lp.timestamp))})</dd>
              <dt>Commit</dt>
              <dd class="mono">${escapeHtml(lp.short_hash)} by ${escapeHtml(lp.author)}</dd>
            ` : ''}
            ${exactPush ? `
              <dt>Local push</dt>
              <dd>${escapeHtml(formatExactDate(exactPush.timestamp))} to <span style="font-family:var(--font-mono);font-size:0.78rem;">${escapeHtml(exactPush.branch)}</span></dd>
            ` : ''}
            ${g.remote_url ? `
              <dt>Remote</dt>
              <dd class="mono">${escapeHtml(g.remote_url)}</dd>
            ` : ''}
          </dl>
        </div>
      `;

      if (g.dirty_count > 0 && g.dirty_files && g.dirty_files.length > 0) {
        html += `
          <div class="sheet-section">
            <h3>Uncommitted changes (${g.dirty_count})</h3>
            <ul class="dirty-list">
              ${g.dirty_files.map(f => '<li>' + escapeHtml(f) + '</li>').join('')}
            </ul>
          </div>
        `;
      }

      html += `
        <div class="sheet-section">
          <h3>Recent commits</h3>
          <ul class="timeline">
            ${(g.recent_commits || []).map(c => `
              <li>
                <div class="tl-top">
                  ${commitBase
                    ? `<a class="tl-sha" href="${escapeHtml(commitBase + c.hash)}" target="_blank" rel="noopener">${escapeHtml(c.short_hash)}</a>`
                    : `<span class="tl-sha">${escapeHtml(c.short_hash)}</span>`
                  }
                  <span class="tl-date">${escapeHtml(formatExactDate(c.timestamp))}</span>
                </div>
                <div class="tl-msg">${escapeHtml(c.subject)}</div>
                <div class="tl-author">${escapeHtml(c.author)}</div>
              </li>
            `).join('') || '<li>No commits recorded yet.</li>'}
          </ul>
        </div>
      `;
    } else {
      html += `
        <div class="sheet-section">
          <h3>Directory details</h3>
          <dl class="kv-grid">
            <dt>Git</dt>
            <dd>Not a Git repository</dd>
            <dt>Stack</dt>
            <dd>${escapeHtml(p.stack)}</dd>
            <dt>Modified</dt>
            <dd>${escapeHtml(formatExactDate(p.mtime))}</dd>
          </dl>
        </div>
      `;
    }

    sheetBodyEl.innerHTML = html;
  }

  function openInspector(projectName) {
    const proj = (data.projects || []).find(p => p.name === projectName);
    if (!proj) return;

    inspectedProjectName = proj.name;
    renderInspectorContent(proj);
    renderProjects();

    const wasClosed = !sheetIsOpen && !sheetEl.classList.contains('is-visible');
    sheetIsOpen = true;
    sheetEl.classList.add('is-visible');
    sheetEl.setAttribute('aria-hidden', 'false');
    scrimEl.classList.add('is-open');

    if (wasClosed) {
      sheetSpring.setImmediate(getClosedOffset());
    }
    // Critically damped open (§4: damping 1.0, response 0.34)
    sheetSpring.animateTo(0, { damping: 1.0, response: 0.34 });
  }

  function closeInspector(releaseVelocity = null) {
    if (!sheetIsOpen && !sheetEl.classList.contains('is-visible')) return;
    sheetIsOpen = false;
    inspectedProjectName = null;
    renderProjects();

    const closed = getClosedOffset();
    // If dismissed via flick, hand off velocity with gentle damping (§5)
    sheetSpring.animateTo(closed, {
      velocity: releaseVelocity,
      damping: 1.0,
      response: 0.3
    });
  }

  // Direct manipulation drag-to-dismiss on the inspector sheet (§2, §3, §5, §6, §9)
  let dragActive = false;
  let dragStartCoord = 0;
  let dragStartOffset = 0;
  let dragHistory = [];

  sheetGrabHeader.addEventListener('pointerdown', (e) => {
    if (e.target.closest('button')) return;
    dragActive = true;
    sheetGrabHeader.setPointerCapture(e.pointerId);
    // Interrupt live animation seamlessly from current presentation value (§3)
    sheetSpring.stop();
    dragStartCoord = isMobileSheet() ? e.clientY : e.clientX;
    dragStartOffset = sheetSpring.value;
    dragHistory = [{ t: performance.now(), v: dragStartOffset }];
  });

  sheetGrabHeader.addEventListener('pointermove', (e) => {
    if (!dragActive) return;
    const coord = isMobileSheet() ? e.clientY : e.clientX;
    const rawOffset = dragStartOffset + (coord - dragStartCoord);
    const dim = getClosedOffset();
    // Rubber-band if dragged past open resting position (< 0) (§9)
    const clamped = rawOffset < 0 ? rubberband(rawOffset, dim, 0.35) : rawOffset;
    sheetSpring.setImmediate(clamped);

    const now = performance.now();
    dragHistory.push({ t: now, v: clamped });
    while (dragHistory.length > 1 && now - dragHistory[0].t > 90) {
      dragHistory.shift();
    }
  });

  function endSheetDrag(e) {
    if (!dragActive) return;
    dragActive = false;
    try { sheetGrabHeader.releasePointerCapture(e.pointerId); } catch (_) {}

    // Compute release velocity in px/s
    let velocity = 0;
    if (dragHistory.length >= 2) {
      const first = dragHistory[0];
      const last = dragHistory[dragHistory.length - 1];
      const dt = (last.t - first.t) / 1000;
      if (dt > 0.004) {
        velocity = (last.v - first.v) / dt;
      }
    }

    const closed = getClosedOffset();
    const projected = sheetSpring.value + projectMomentum(velocity, 0.996);

    if (projected > closed * 0.38) {
      closeInspector(velocity);
    } else {
      // Snap back open with slight under-damped bounce when flicked (§4)
      sheetIsOpen = true;
      sheetSpring.animateTo(0, {
        velocity,
        damping: Math.abs(velocity) > 350 ? 0.84 : 1.0,
        response: 0.32
      });
    }
  }

  sheetGrabHeader.addEventListener('pointerup', endSheetDrag);
  sheetGrabHeader.addEventListener('pointercancel', endSheetDrag);

  sheetCloseBtn.addEventListener('click', () => closeInspector());
  scrimEl.addEventListener('click', () => closeInspector());

  // Copy button inside inspector
  sheetBodyEl.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-copy]');
    if (!btn) return;
    const text = btn.getAttribute('data-copy');
    try {
      await navigator.clipboard.writeText(text);
      showToast('Copied to clipboard');
    } catch (_) {
      showToast('Copy failed');
    }
  });

  // Card click & keyboard open
  containerEl.addEventListener('click', (e) => {
    if (e.target.closest('[data-stop-inspect="true"]')) return;
    const card = e.target.closest('.card');
    if (!card) return;
    openInspector(card.getAttribute('data-project'));
  });

  containerEl.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const card = e.target.closest('.card');
    if (!card || e.target.closest('a, button')) return;
    e.preventDefault();
    openInspector(card.getAttribute('data-project'));
  });

  // Filter, sort, search, view controls
  filterButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      activeFilter = btn.dataset.filter;
      filterButtons.forEach(b => b.setAttribute('aria-pressed', String(b === btn)));
      positionSegThumb(false);
      renderProjects();
    });
  });

  viewButtons.forEach(btn => {
    btn.addEventListener('click', () => applyViewMode(btn.dataset.view, false));
  });

  sortEl.addEventListener('change', () => {
    activeSort = sortEl.value;
    renderProjects();
  });

  searchEl.addEventListener('input', () => {
    searchQuery = searchEl.value;
    renderProjects();
  });

  async function refreshWorkspace() {
    refreshBtn.classList.add('is-loading');
    refreshBtn.disabled = true;
    try {
      const res = await fetch('?format=json', { cache: 'no-store' });
      if (res.ok) {
        data = await res.json();
        renderHeader();
        renderProjects();
        if (inspectedProjectName) {
          const updated = (data.projects || []).find(p => p.name === inspectedProjectName);
          if (updated) renderInspectorContent(updated);
        }
        showToast('Workspace refreshed');
      }
    } catch (err) {
      showToast('Refresh failed');
    } finally {
      refreshBtn.classList.remove('is-loading');
      refreshBtn.disabled = false;
    }
  }

  refreshBtn.addEventListener('click', refreshWorkspace);

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && sheetIsOpen) {
      closeInspector();
      return;
    }
    if (e.target && ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) {
      if (e.key === 'Escape' && e.target === searchEl) {
        searchEl.value = '';
        searchQuery = '';
        searchEl.blur();
        renderProjects();
      }
      return;
    }
    if (e.key === '/') {
      e.preventDefault();
      searchEl.focus();
    } else if (e.key === 'r' || e.key === 'R') {
      e.preventDefault();
      refreshWorkspace();
    }
  });

  window.addEventListener('resize', () => {
    positionSegThumb(true);
    if (!sheetIsOpen) {
      sheetSpring.setImmediate(getClosedOffset());
    }
  });

  renderHeader();
  applyViewMode(activeView, true);
  renderProjects();
  requestAnimationFrame(() => positionSegThumb(true));
})();
</script>
</body>
</html>
