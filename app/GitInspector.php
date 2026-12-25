<?php
declare(strict_types=1);

namespace Localhost;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Read-only Git repository inspector with bounded subprocess timeouts
 * and accurate health classification.
 */
final class GitInspector
{
    private const PROCESS_TIMEOUT_SECONDS = 3.0;
    private ?bool $gitAvailable = null;

    public function __construct(private readonly string $gitBinary = 'git')
    {
    }

    public function isGitAvailable(): bool
    {
        if ($this->gitAvailable !== null) {
            return $this->gitAvailable;
        }
        $res = $this->execProcess([$this->gitBinary, '--version']);
        $this->gitAvailable = $res['ok'];
        return $this->gitAvailable;
    }

    /**
     * Inspect a project directory. Returns null if the directory is not a Git repository.
     *
     * @return array<string, mixed>|null
     */
    public function inspect(string $projectPath): ?array
    {
        $gitMarker = $projectPath . '/.git';
        if (!file_exists($gitMarker)) {
            return null;
        }

        if (!$this->isGitAvailable()) {
            return $this->unavailableResult('Git executable is not available in the server PATH.');
        }

        if (!is_readable($gitMarker)) {
            return $this->unavailableResult('Repository metadata (.git) is not readable by the web server user.');
        }

        $gitDir = $this->resolveGitDir($projectPath);
        if ($gitDir === null) {
            return $this->unavailableResult('Could not resolve .git directory.');
        }

        $branchRes = $this->runGit($projectPath, ['rev-parse', '--abbrev-ref', 'HEAD']);
        if (!$branchRes['ok']) {
            // Handle brand-new repo with no commits yet
            $symRes = $this->runGit($projectPath, ['symbolic-ref', '--short', 'HEAD']);
            if ($symRes['ok'] && $symRes['out'] !== '') {
                $currentBranch = $symRes['out'];
            } else {
                return $this->unavailableResult('Git could not inspect this repository: ' . ($branchRes['err'] ?: 'unknown error'));
            }
        } else {
            $currentBranch = $branchRes['out'] !== '' ? $branchRes['out'] : 'detached';
        }

        // Remote URL
        $remoteRes = $this->runGit($projectPath, ['remote', 'get-url', 'origin']);
        if (!$remoteRes['ok'] || $remoteRes['out'] === '') {
            $remotesList = $this->runGit($projectPath, ['remote']);
            $firstRemote = $remotesList['ok'] ? trim(explode("\n", $remotesList['out'])[0] ?? '') : '';
            if ($firstRemote !== '') {
                $remoteRes = $this->runGit($projectPath, ['remote', 'get-url', $firstRemote]);
            }
        }
        $remoteRawUrl = $remoteRes['ok'] ? $remoteRes['out'] : '';
        $remoteWebUrl = $this->normalizeRemoteWebUrl($remoteRawUrl);

        // Upstream tracking branch & ahead/behind against locally cached tracking ref
        $upstreamRes = $this->runGit($projectPath, ['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
        $upstreamBranch = ($upstreamRes['ok'] && $upstreamRes['out'] !== '' && !str_starts_with($upstreamRes['out'], '-'))
            ? $upstreamRes['out']
            : null;

        $ahead = 0;
        $behind = 0;
        if ($upstreamBranch !== null) {
            $abRes = $this->runGit($projectPath, ['rev-list', '--left-right', '--count', 'HEAD...' . $upstreamBranch]);
            if ($abRes['ok'] && preg_match('/^(\d+)\s+(\d+)$/', $abRes['out'], $m)) {
                $ahead = (int)$m[1];
                $behind = (int)$m[2];
            }
        }

        // Working tree breakdown: staged, modified, untracked
        $statusRes = $this->runGit($projectPath, ['status', '--porcelain', '--untracked-files=normal']);
        $stagedCount = 0;
        $modifiedCount = 0;
        $untrackedCount = 0;
        $changedFiles = [];

        if ($statusRes['ok'] && $statusRes['out'] !== '') {
            $lines = explode("\n", $statusRes['out']);
            foreach ($lines as $line) {
                if (strlen($line) < 3) {
                    continue;
                }
                $x = $line[0];
                $y = $line[1];
                if ($x === '?' && $y === '?') {
                    $untrackedCount++;
                } else {
                    if ($x !== ' ' && $x !== '?') {
                        $stagedCount++;
                    }
                    if ($y !== ' ' && $y !== '?') {
                        $modifiedCount++;
                    }
                }
                if (count($changedFiles) < 10) {
                    $changedFiles[] = [
                        'code' => trim($x . $y),
                        'path' => trim(substr($line, 3)),
                    ];
                }
            }
        }
        $dirtyCount = $stagedCount + $modifiedCount + $untrackedCount;

        // 1. Exact local "update by push" event from reflogs
        $localPush = $this->findLastLocalPushEvent($gitDir);

        // 2. Latest commit across locally cached remote-tracking refs
        $remoteRefRes = $this->runGit($projectPath, [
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

        // 3. Fallback: latest local HEAD commit
        $headRes = $this->runGit($projectPath, [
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

        // Choose primary push/sync record
        $pushKind = 'local';
        $pushInfo = null;
        if ($localPush !== null && ($latestRemote === null || $localPush['timestamp'] >= $latestRemote['timestamp'] - 5)) {
            $commitMeta = $this->runGit($projectPath, [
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
                'label' => 'Cached remote',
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

        // Recent commits
        $logTarget = ($upstreamBranch !== null && !str_starts_with($upstreamBranch, '-')) ? $upstreamBranch : 'HEAD';
        $recentRes = $this->runGit($projectPath, [
            'log',
            '-n',
            '6',
            '--format=%h%x1f%H%x1f%an%x1f%ct%x1f%s',
            $logTarget,
            '--',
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

        // Classify health state accurately
        $classification = $this->classifyHealth(
            $remoteRawUrl,
            $upstreamBranch,
            $ahead,
            $behind,
            $stagedCount,
            $modifiedCount,
            $untrackedCount
        );

        return [
            'available' => true,
            'error' => null,
            'branch' => $currentBranch,
            'upstream' => $upstreamBranch,
            'remote_url' => $remoteRawUrl,
            'remote_web_url' => $remoteWebUrl,
            'ahead' => $ahead,
            'behind' => $behind,
            'staged_count' => $stagedCount,
            'modified_count' => $modifiedCount,
            'untracked_count' => $untrackedCount,
            'dirty_count' => $dirtyCount,
            'changed_files' => $changedFiles,
            'health_state' => $classification['state'],
            'health_label' => $classification['label'],
            'health_severity' => $classification['severity'],
            'health_explanation' => $classification['explanation'],
            'needs_attention' => $classification['needs_attention'],
            'remote_ref_note' => $upstreamBranch !== null
                ? 'Compared against locally cached remote-tracking ref (' . $upstreamBranch . '); run git fetch to verify live remote state.'
                : null,
            'push_kind' => $pushKind,
            'last_push' => $pushInfo,
            'last_local_push_event' => $localPush,
            'recent_commits' => $recentCommits,
        ];
    }

    /**
     * @return array{state: string, label: string, severity: string, explanation: string, needs_attention: bool}
     */
    private function classifyHealth(
        string $remoteRawUrl,
        ?string $upstreamBranch,
        int $ahead,
        int $behind,
        int $stagedCount,
        int $modifiedCount,
        int $untrackedCount
    ): array {
        if ($ahead > 0 && $behind > 0) {
            return [
                'state' => 'diverged',
                'label' => 'Diverged',
                'severity' => 'error',
                'explanation' => sprintf(
                    'Local branch has %d unpushed commit(s) and is %d commit(s) behind cached %s. Rebase or merge before pushing.',
                    $ahead,
                    $behind,
                    $upstreamBranch ?? 'remote'
                ),
                'needs_attention' => true,
            ];
        }

        if ($stagedCount > 0 || $modifiedCount > 0) {
            $trackedDirty = $stagedCount + $modifiedCount;
            return [
                'state' => 'modified',
                'label' => $trackedDirty . ' modified',
                'severity' => 'warning',
                'explanation' => sprintf(
                    'Working tree has %d staged and %d unstaged change(s)%s. Review and commit or stash.',
                    $stagedCount,
                    $modifiedCount,
                    $untrackedCount > 0 ? sprintf(' plus %d untracked file(s)', $untrackedCount) : ''
                ),
                'needs_attention' => true,
            ];
        }

        if ($untrackedCount > 0) {
            return [
                'state' => 'untracked',
                'label' => $untrackedCount . ' untracked',
                'severity' => 'warning',
                'explanation' => sprintf(
                    'Working tree has %d untracked file(s). Add them to Git or update .gitignore.',
                    $untrackedCount
                ),
                'needs_attention' => true,
            ];
        }

        if ($ahead > 0) {
            return [
                'state' => 'ahead',
                'label' => $ahead . ' ahead',
                'severity' => 'warning',
                'explanation' => sprintf(
                    'Local branch is %d commit(s) ahead of cached %s. Run git push when ready.',
                    $ahead,
                    $upstreamBranch ?? 'remote'
                ),
                'needs_attention' => true,
            ];
        }

        if ($behind > 0) {
            return [
                'state' => 'behind',
                'label' => $behind . ' behind',
                'severity' => 'warning',
                'explanation' => sprintf(
                    'Local branch is %d commit(s) behind cached %s. Run git pull to update.',
                    $behind,
                    $upstreamBranch ?? 'remote'
                ),
                'needs_attention' => true,
            ];
        }

        if ($remoteRawUrl === '') {
            return [
                'state' => 'no_remote',
                'label' => 'No remote',
                'severity' => 'neutral',
                'explanation' => 'Repository has no remote configured. Commits exist locally only.',
                'needs_attention' => false,
            ];
        }

        if ($upstreamBranch === null) {
            return [
                'state' => 'no_upstream',
                'label' => 'No upstream',
                'severity' => 'warning',
                'explanation' => 'Current branch has no upstream tracking branch. Push with git push -u origin <branch>.',
                'needs_attention' => true,
            ];
        }

        return [
            'state' => 'clean',
            'label' => 'Clean',
            'severity' => 'ok',
            'explanation' => sprintf(
                'Working tree is clean and matches locally cached %s.',
                $upstreamBranch
            ),
            'needs_attention' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailableResult(string $reason): array
    {
        return [
            'available' => false,
            'error' => $reason,
            'branch' => null,
            'upstream' => null,
            'remote_url' => '',
            'remote_web_url' => null,
            'ahead' => 0,
            'behind' => 0,
            'staged_count' => 0,
            'modified_count' => 0,
            'untracked_count' => 0,
            'dirty_count' => 0,
            'changed_files' => [],
            'health_state' => 'unavailable',
            'health_label' => 'Unavailable',
            'health_severity' => 'error',
            'health_explanation' => $reason,
            'needs_attention' => true,
            'remote_ref_note' => null,
            'push_kind' => 'unavailable',
            'last_push' => null,
            'last_local_push_event' => null,
            'recent_commits' => [],
        ];
    }

    private function resolveGitDir(string $projectPath): ?string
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
                if (is_dir($resolved) && is_readable($resolved)) {
                    return $resolved;
                }
            }
        }
        return null;
    }

    /**
     * @return array{timestamp: int, branch: string, hash: string, actor: string, action: string}|null
     */
    private function findLastLocalPushEvent(string $gitDir): ?array
    {
        $remoteLogsDir = $gitDir . '/logs/refs/remotes';
        if (!is_dir($remoteLogsDir) || !is_readable($remoteLogsDir)) {
            return null;
        }

        $latestPush = null;
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($remoteLogsDir, FilesystemIterator::SKIP_DOTS)
            );
        } catch (\Throwable) {
            return null;
        }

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

    private function normalizeRemoteWebUrl(string $rawUrl): ?string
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
     * @param array<int, string> $args
     * @return array{ok: bool, out: string, err: string}
     */
    private function runGit(string $repoPath, array $args): array
    {
        $cmd = array_merge([$this->gitBinary, '-c', 'safe.directory=' . $repoPath, '-C', $repoPath], $args);
        return $this->execProcess($cmd);
    }

    /**
     * Execute a command safely with bounded timeout and no shell interpolation.
     *
     * @param array<int, string> $cmd
     * @return array{ok: bool, out: string, err: string}
     */
    private function execProcess(array $cmd): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $env = [
            'LC_ALL' => 'C',
            'GIT_TERMINAL_PROMPT' => '0',
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes, null, $env);
        if (!is_resource($proc)) {
            return ['ok' => false, 'out' => '', 'err' => 'Failed to start process'];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + self::PROCESS_TIMEOUT_SECONDS;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($proc);
            $read = [];
            if (!feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (!feof($pipes[2])) {
                $read[] = $pipes[2];
            }

            if ($read !== []) {
                $write = null;
                $except = null;
                $remaining = max(0.0, $deadline - microtime(true));
                $sec = (int)floor($remaining);
                $usec = (int)(($remaining - $sec) * 1000000);
                @stream_select($read, $write, $except, $sec, $usec);

                foreach ($read as $stream) {
                    $chunk = fread($stream, 8192);
                    if ($chunk !== false && $chunk !== '') {
                        if ($stream === $pipes[1]) {
                            $stdout .= $chunk;
                        } else {
                            $stderr .= $chunk;
                        }
                    }
                }
            }

            if (!$status['running']) {
                break;
            }

            if (microtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($proc, 9);
                break;
            }

            if ($read === []) {
                usleep(5000);
            }
        }

        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($proc);
        if ($timedOut) {
            return ['ok' => false, 'out' => '', 'err' => 'Git command timed out'];
        }

        return [
            'ok' => $exitCode === 0,
            'out' => rtrim($stdout, "\r\n"),
            'err' => trim($stderr),
        ];
    }
}
