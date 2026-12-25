<?php
declare(strict_types=1);

/**
 * Automated Test Suite for Localhost — Developer Command Center
 * Run: php tests/run.php
 */

$root = dirname(__DIR__);
require_once $root . '/app/Config.php';
require_once $root . '/app/Http/Security.php';
require_once $root . '/app/Http/Response.php';
require_once $root . '/app/ProjectDetector.php';
require_once $root . '/app/NginxVhostDiscovery.php';
require_once $root . '/app/GitInspector.php';
require_once $root . '/app/PreferencesStore.php';
require_once $root . '/app/ServiceMonitor.php';
require_once $root . '/app/WorkspaceScanner.php';

use Localhost\Config;
use Localhost\GitInspector;
use Localhost\Http\Security;
use Localhost\NginxVhostDiscovery;
use Localhost\PreferencesStore;
use Localhost\ProjectDetector;
use Localhost\ServiceMonitor;
use Localhost\WorkspaceScanner;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  [PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  [FAIL] {$name}: {$e->getMessage()}\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($msg !== '' ? $msg . ' — ' : '') .
            'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function runCmd(array $cmd, ?string $cwd = null): void
{
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['LC_ALL' => 'C']);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn command: ' . implode(' ', $cmd));
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException('Command failed (' . $code . '): ' . $err . ' ' . $out);
    }
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    @chmod($dir, 0755);
    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir . '/' . $item;
        @chmod($p, 0755);
        if (is_dir($p) && !is_link($p)) {
            removeDirRecursive($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

$tmpBase = sys_get_temp_dir() . '/localhost_test_' . bin2hex(random_bytes(5));
mkdir($tmpBase, 0755, true);

try {
    echo "Running Localhost Command Center tests...\n\n";

    // 1. ProjectDetector multi-technology & priority tests
    test('ProjectDetector identifies frameworks, languages, multi-tech stacks, avoids name-only false positives, and caches results', function () use ($tmpBase) {
        $det = new ProjectDetector($tmpBase . '/det_cache');

        // WordPress + PHP (WordPress must be primary; must NOT classify as MySQL merely for wpdb)
        $wp = $tmpBase . '/det_wp';
        mkdir($wp . '/wp-includes', 0755, true);
        mkdir($wp . '/wp-content', 0755, true);
        file_put_contents($wp . '/index.php', '<?php // wp');
        file_put_contents($wp . '/wp-includes/class-wpdb.php', '<?php');
        $wpRes = $det->detect('det_wp', $wp);
        assertSame('WordPress', $wpRes['stack']);
        assertSame('wordpress', $wpRes['primary_tech']);
        $wpIds = array_column($wpRes['technologies'], 'id');
        assertTrue(in_array('php', $wpIds, true), 'WordPress should include PHP as secondary');
        assertTrue(!in_array('mysql', $wpIds, true), 'WordPress should not be classified as MySQL merely for wpdb');

        // PHP app with ext-pdo_mysql: PHP is primary detected, MySQL is marked inferred (not primary)
        $phpDb = $tmpBase . '/det_php_db';
        mkdir($phpDb, 0755, true);
        file_put_contents($phpDb . '/composer.json', json_encode(['require' => ['php' => '>=8.2', 'ext-pdo_mysql' => '*']]));
        $phpDbRes = $det->detect('det_php_db', $phpDb);
        assertSame('php', $phpDbRes['primary_tech']);
        $mysqlEntry = null;
        foreach ($phpDbRes['technologies'] as $t) {
            if ($t['id'] === 'mysql') {
                $mysqlEntry = $t;
            }
        }
        assertTrue($mysqlEntry !== null && $mysqlEntry['role'] === 'inferred', 'Database driver dependency should be labeled inferred');

        // Cache invalidation when a new framework marker file is added + bypassCache check
        $cacheDir = $tmpBase . '/det_cache_proj';
        mkdir($cacheDir, 0755, true);
        file_put_contents($cacheDir . '/index.html', '<h1>Static</h1>');
        assertSame('html', $det->detect('det_cache_proj', $cacheDir)['primary_tech']);
        file_put_contents($cacheDir . '/astro.config.mjs', 'export default {};');
        touch($cacheDir . '/astro.config.mjs', time() + 2);
        assertSame('astro', $det->detect('det_cache_proj', $cacheDir)['primary_tech'], 'Cache should invalidate when astro.config.mjs is added');
        assertSame('astro', $det->detect('det_cache_proj', $cacheDir, true)['primary_tech'], 'bypassCache should rescan cleanly');

        // Laravel + PHP
        $lav = $tmpBase . '/det_laravel';
        mkdir($lav . '/bootstrap', 0755, true);
        file_put_contents($lav . '/artisan', '#!/usr/bin/env php');
        file_put_contents($lav . '/bootstrap/app.php', '<?php');
        file_put_contents($lav . '/composer.json', json_encode(['require' => ['laravel/framework' => '^11.0']]));
        $lavRes = $det->detect('det_laravel', $lav);
        assertSame('laravel', $lavRes['primary_tech']);
        assertTrue(in_array('php', array_column($lavRes['technologies'], 'id'), true));

        // Astro + Node.js + PHP API endpoint
        $astro = $tmpBase . '/det_astro';
        mkdir($astro . '/dist/api', 0755, true);
        file_put_contents($astro . '/astro.config.mjs', 'export default {};');
        file_put_contents($astro . '/package.json', json_encode(['dependencies' => ['astro' => '^4.0']]));
        file_put_contents($astro . '/dist/api/contact.php', '<?php');
        $astroRes = $det->detect('det_astro', $astro);
        assertSame('astro', $astroRes['primary_tech']);
        $astroIds = array_column($astroRes['technologies'], 'id');
        assertTrue(in_array('nodejs', $astroIds, true));
        assertTrue(in_array('php', $astroIds, true));

        // Next.js + React + Node.js
        $next = $tmpBase . '/det_next';
        mkdir($next, 0755, true);
        file_put_contents($next . '/next.config.mjs', 'export default {};');
        file_put_contents($next . '/package.json', json_encode(['dependencies' => ['next' => '^15.0', 'react' => '^19.0']]));
        $nextRes = $det->detect('det_next', $next);
        assertSame('nextjs', $nextRes['primary_tech']);
        assertTrue(in_array('react', array_column($nextRes['technologies'], 'id'), true));

        // Vue.js
        $vue = $tmpBase . '/det_vue';
        mkdir($vue, 0755, true);
        file_put_contents($vue . '/package.json', json_encode(['dependencies' => ['vue' => '^3.4']]));
        assertSame('vue', $det->detect('det_vue', $vue)['primary_tech']);

        // Angular
        $ng = $tmpBase . '/det_angular';
        mkdir($ng, 0755, true);
        file_put_contents($ng . '/angular.json', '{}');
        file_put_contents($ng . '/package.json', json_encode(['dependencies' => ['@angular/core' => '^18.0']]));
        assertSame('angular', $det->detect('det_angular', $ng)['primary_tech']);

        // Standalone React + npm scripts
        $react = $tmpBase . '/det_react';
        mkdir($react, 0755, true);
        file_put_contents($react . '/package.json', json_encode(['dependencies' => ['react' => '^19.0.0'], 'scripts' => ['dev' => 'vite']]));
        $res = $det->detect('det_react', $react);
        assertSame('react', $res['primary_tech']);
        assertSame(['dev'], $res['runtime']['npm_scripts']);

        // Django + Python
        $dj = $tmpBase . '/det_django';
        mkdir($dj . '/myproj', 0755, true);
        file_put_contents($dj . '/manage.py', '#!/usr/bin/env python');
        file_put_contents($dj . '/myproj/settings.py', 'DEBUG = True');
        file_put_contents($dj . '/requirements.txt', "Django==5.1\n");
        $djRes = $det->detect('det_django', $dj);
        assertSame('django', $djRes['primary_tech']);
        assertTrue(in_array('python', array_column($djRes['technologies'], 'id'), true));

        // Flask + Python
        $fl = $tmpBase . '/det_flask';
        mkdir($fl, 0755, true);
        file_put_contents($fl . '/requirements.txt', "flask>=3.0\n");
        $flRes = $det->detect('det_flask', $fl);
        assertSame('flask', $flRes['primary_tech']);
        assertTrue(in_array('python', array_column($flRes['technologies'], 'id'), true));

        // Static HTML
        $static = $tmpBase . '/det_static';
        mkdir($static, 0755, true);
        file_put_contents($static . '/index.html', '<h1>Hi</h1>');
        assertSame('html', $det->detect('det_static', $static)['primary_tech']);

        // Adminer database tool (detected by signature, not just folder name)
        $adm = $tmpBase . '/dbtool';
        mkdir($adm, 0755, true);
        file_put_contents($adm . '/index.php', "<?php\n// Adminer - Compact database management\n");
        $admRes = $det->detect('dbtool', $adm);
        assertSame('mysql', $admRes['primary_tech']);
        assertTrue($admRes['is_utility']);

        // Anti-false-positive: folder named "wordpress-notes" with no WP files -> unknown
        $fake = $tmpBase . '/wordpress-notes';
        mkdir($fake, 0755, true);
        $fakeRes = $det->detect('wordpress-notes', $fake);
        assertSame('unknown', $fakeRes['primary_tech']);
        assertSame('Directory', $fakeRes['stack']);
    });

    // 2. NginxVhostDiscovery tests
    test('NginxVhostDiscovery parses custom vhosts and ignores default _ and comments', function () {
        $disc = new NginxVhostDiscovery('/nonexistent');
        $conf = <<<NGINX
server {
    listen 80 default_server;
    root /var/www/html;
    server_name _;
}
server {
    listen 80;
    # server_name commented.local;
    server_name velocityark.local;
    root /var/www/html/velocityark/dist;
}
server {
    listen 443 ssl;
    server_name secure.local;
    root /var/www/html/secureapp/public;
}
NGINX;
        $map = $disc->parseServerBlocks($conf, '/var/www/html/');
        assertSame('http://velocityark.local/', $map['velocityark'] ?? null);
        assertSame('https://secure.local/', $map['secureapp'] ?? null);
        assertSame(2, count($map));
    });

    // 3. GitInspector health state tests
    test('GitInspector distinguishes non-git, no_remote, no_upstream, clean, untracked, modified, ahead, behind, diverged, and missing binary', function () use ($tmpBase) {
        $inspector = new GitInspector('git');

        // Non-git
        $plain = $tmpBase . '/plain dir';
        mkdir($plain, 0755, true);
        assertSame(null, $inspector->inspect($plain));

        // Bare remote
        $bare = $tmpBase . '/remote.git';
        mkdir($bare, 0755, true);
        runCmd(['git', 'init', '--bare', '-b', 'main', $bare]);

        // Repo with special chars & spaces in directory name
        $repo = $tmpBase . '/my project (test)';
        mkdir($repo, 0755, true);
        runCmd(['git', 'init', '-b', 'main'], $repo);
        runCmd(['git', 'config', 'user.name', 'Test User'], $repo);
        runCmd(['git', 'config', 'user.email', 'test@example.com'], $repo);
        file_put_contents($repo . '/a.txt', "v1\n");
        runCmd(['git', 'add', 'a.txt'], $repo);
        runCmd(['git', 'commit', '-m', 'Initial commit'], $repo);

        // No remote
        $g = $inspector->inspect($repo);
        assertSame('no_remote', $g['health_state']);
        assertSame(false, $g['needs_attention']);

        // Remote added, no upstream yet
        runCmd(['git', 'remote', 'add', 'origin', $bare], $repo);
        $g = $inspector->inspect($repo);
        assertSame('no_upstream', $g['health_state']);
        assertSame(true, $g['needs_attention']);

        // Push -> clean
        runCmd(['git', 'push', '-u', 'origin', 'main'], $repo);
        $g = $inspector->inspect($repo);
        assertSame('clean', $g['health_state']);
        assertSame('pushed', $g['push_kind']);
        assertSame(false, $g['needs_attention']);

        // Untracked only
        file_put_contents($repo . '/new.txt', "hello\n");
        $g = $inspector->inspect($repo);
        assertSame('untracked', $g['health_state']);
        assertSame(1, $g['untracked_count']);
        unlink($repo . '/new.txt');

        // Modified tracked file
        file_put_contents($repo . '/a.txt', "v2\n");
        $g = $inspector->inspect($repo);
        assertSame('modified', $g['health_state']);
        assertSame(1, $g['modified_count']);

        // Ahead
        runCmd(['git', 'add', 'a.txt'], $repo);
        runCmd(['git', 'commit', '-m', 'Second commit'], $repo);
        $g = $inspector->inspect($repo);
        assertSame('ahead', $g['health_state']);
        assertSame(1, $g['ahead']);
        assertSame(0, $g['behind']);

        // Create second clone to push a diverging commit to bare remote
        $clone2 = $tmpBase . '/clone2';
        runCmd(['git', 'clone', $bare, $clone2]);
        runCmd(['git', 'config', 'user.name', 'Other'], $clone2);
        runCmd(['git', 'config', 'user.email', 'other@example.com'], $clone2);
        file_put_contents($clone2 . '/b.txt', "remote\n");
        runCmd(['git', 'add', 'b.txt'], $clone2);
        runCmd(['git', 'commit', '-m', 'Remote commit'], $clone2);
        runCmd(['git', 'push', 'origin', 'main'], $clone2);

        // Fetch in repo -> diverged (1 ahead, 1 behind)
        runCmd(['git', 'fetch', 'origin'], $repo);
        $g = $inspector->inspect($repo);
        assertSame('diverged', $g['health_state']);
        assertSame(1, $g['ahead']);
        assertSame(1, $g['behind']);

        // Reset to parent -> behind (0 ahead, 1 behind)
        runCmd(['git', 'reset', '--hard', 'HEAD~1'], $repo);
        $g = $inspector->inspect($repo);
        assertSame('behind', $g['health_state']);
        assertSame(0, $g['ahead']);
        assertSame(1, $g['behind']);

        // Missing git executable
        $broken = new GitInspector('/nonexistent/git-binary-xyz');
        $gBroken = $broken->inspect($repo);
        assertSame('unavailable', $gBroken['health_state']);
        assertSame(false, $gBroken['available']);
    });

    // 4. PreferencesStore tests
    test('PreferencesStore validates keys, sanitizes fields, and persists preferences', function () use ($tmpBase) {
        $store = new PreferencesStore($tmpBase . '/storage');

        $bad = $store->updateProject('../etc', ['favorite' => true]);
        assertSame(false, $bad['ok']);

        $ok = $store->updateProject('demo-app', [
            'favorite' => true,
            'pinned' => true,
            'status' => 'paused',
            'alias' => 'Demo Portal',
            'notes' => 'Runs on port 3000',
        ]);
        assertSame(true, $ok['ok']);
        assertSame(true, $ok['persisted']);

        $all = $store->all();
        assertSame(true, $all['demo-app']['favorite']);
        assertSame('paused', $all['demo-app']['status']);
        assertSame('Demo Portal', $all['demo-app']['alias']);

        // Invalid status falls back to active
        $fallback = $store->updateProject('demo-app', ['status' => 'deleted']);
        assertSame('active', $fallback['preference']['status']);
    });

    // 5. ServiceMonitor tests
    test('ServiceMonitor handles unconfigured, unreachable TCP port, and rejects non-loopback HTTP checks', function () {
        $unconf = (new ServiceMonitor([]))->checkAll();
        assertSame(false, $unconf['configured']);

        $mon = new ServiceMonitor([
            ['id' => 'closed', 'name' => 'Closed Port', 'type' => 'tcp_port', 'host' => '127.0.0.1', 'port' => 59999],
            ['id' => 'remote-http', 'name' => 'Blocked Remote', 'type' => 'http_health', 'url' => 'https://example.com/'],
            ['id' => 'bad-type', 'name' => 'Unknown Type', 'type' => 'systemd_unit'],
        ]);
        $res = $mon->checkAll();
        assertSame(true, $res['configured']);
        assertSame(3, $res['summary']['total']);
        assertSame('down', $res['items'][0]['status']);
        assertSame('unknown', $res['items'][1]['status']);
        assertSame('unknown', $res['items'][2]['status']);
    });

    // 6. Security tests
    test('Security enforces loopback access, CSRF verification, and workspace path containment', function () use ($tmpBase) {
        assertTrue(Security::isLoopbackIp('127.0.0.1'));
        assertTrue(Security::isLoopbackIp('::1'));
        assertTrue(!Security::isLoopbackIp('192.168.1.50'));

        assertTrue(Security::verifyCsrfToken('abc123', 'abc123'));
        assertTrue(!Security::verifyCsrfToken('abc124', 'abc123'));
        assertTrue(!Security::verifyCsrfToken('', 'abc123'));

        $inside = $tmpBase . '/inside_dir';
        mkdir($inside, 0755, true);
        assertTrue(Security::isPathInsideWorkspace($tmpBase, $inside));
        assertTrue(!Security::isPathInsideWorkspace($tmpBase, '/etc'));
    });

    // 7. WorkspaceScanner integration test (including excluded dirs & unreadable dir)
    test('WorkspaceScanner excludes internal app dirs and handles unreadable directories gracefully', function () use ($tmpBase) {
        $wsDir = $tmpBase . '/ws';
        mkdir($wsDir . '/app', 0755, true);
        mkdir($wsDir . '/assets', 0755, true);
        mkdir($wsDir . '/proj_alpha', 0755, true);
        file_put_contents($wsDir . '/proj_alpha/index.php', '<?php echo 1;');

        $locked = $wsDir . '/proj_locked';
        mkdir($locked, 0000, true);

        $cfg = new Config([
            'workspace_root' => $wsDir,
            'storage_dir' => $tmpBase . '/ws_storage',
            'nginx_sites_dir' => '/nonexistent',
        ]);
        $scanner = new WorkspaceScanner(
            $cfg,
            new ProjectDetector(),
            new GitInspector('git'),
            new NginxVhostDiscovery($cfg->nginxSitesDir),
            new PreferencesStore($cfg->storageDir)
        );

        $result = $scanner->scan();
        $names = array_column($result['projects'], 'name');
        assertTrue(!in_array('app', $names, true), 'Internal app dir should be excluded');
        assertTrue(!in_array('assets', $names, true), 'Internal assets dir should be excluded');
        assertTrue(in_array('proj_alpha', $names, true), 'proj_alpha should be discovered');
        assertTrue(in_array('proj_locked', $names, true), 'proj_locked should be listed');

        $lockedProj = null;
        foreach ($result['projects'] as $p) {
            if ($p['name'] === 'proj_locked') {
                $lockedProj = $p;
            }
        }
        assertTrue($lockedProj !== null && $lockedProj['readable'] === false);
        assertSame(1, $result['counts']['attention']);
    });

    echo "\nResult: {$passed} passed, {$failed} failed.\n";
    exit($failed === 0 ? 0 : 1);
} finally {
    removeDirRecursive($tmpBase);
}
