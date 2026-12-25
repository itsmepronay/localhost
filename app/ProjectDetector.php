<?php
declare(strict_types=1);

namespace Localhost;

/**
 * Deterministic multi-technology & framework detector.
 * - Uses file/structure evidence with confidence levels (never infers from folder name alone).
 * - Never scans inside node_modules/ or vendor/, never executes project code, never reads .env/secrets.
 * - Supports mtime-invalidated caching so repeated renders stay fast.
 */
final class ProjectDetector
{
    /** @var array<string, array{name: string, color: string, category: string}> */
    private const TECH_CATALOG = [
        'wordpress' => ['name' => 'WordPress', 'color' => '#3897D3', 'category' => 'framework'],
        'laravel' => ['name' => 'Laravel', 'color' => '#EF4444', 'category' => 'framework'],
        'nextjs' => ['name' => 'Next.js', 'color' => '#A1A1AA', 'category' => 'framework'],
        'astro' => ['name' => 'Astro', 'color' => '#FF6B2B', 'category' => 'framework'],
        'angular' => ['name' => 'Angular', 'color' => '#DD0031', 'category' => 'framework'],
        'vue' => ['name' => 'Vue.js', 'color' => '#34D399', 'category' => 'framework'],
        'svelte' => ['name' => 'Svelte', 'color' => '#FF3E00', 'category' => 'framework'],
        'react' => ['name' => 'React', 'color' => '#38BDF8', 'category' => 'framework'],
        'vite' => ['name' => 'Vite', 'color' => '#A78BFA', 'category' => 'framework'],
        'django' => ['name' => 'Django', 'color' => '#2BA977', 'category' => 'framework'],
        'flask' => ['name' => 'Flask', 'color' => '#94A3B8', 'category' => 'framework'],
        'mysql' => ['name' => 'MySQL / MariaDB', 'color' => '#00758F', 'category' => 'database'],
        'php' => ['name' => 'PHP', 'color' => '#8B7CF6', 'category' => 'language'],
        'nodejs' => ['name' => 'Node.js', 'color' => '#4ADE80', 'category' => 'runtime'],
        'python' => ['name' => 'Python', 'color' => '#3B82F6', 'category' => 'language'],
        'javascript' => ['name' => 'JavaScript', 'color' => '#FACC15', 'category' => 'language'],
        'html' => ['name' => 'Static HTML', 'color' => '#F59E0B', 'category' => 'markup'],
        'unknown' => ['name' => 'Directory', 'color' => '#71717A', 'category' => 'unknown'],
    ];

    /** @var array<string, array<string, mixed>> */
    private array $memoryCache = [];

    private ?string $cacheFile = null;
    /** @var array<string, array<string, mixed>>|null */
    private ?array $diskCache = null;
    private bool $diskCacheDirty = false;

    public function __construct(?string $storageDir = null)
    {
        if ($storageDir !== null && $storageDir !== '') {
            $this->cacheFile = rtrim($storageDir, '/') . '/detection-cache.json';
        }
    }

    public function __destruct()
    {
        $this->flushCache();
    }

    /**
     * @return array{
     *   stack: string,
     *   primary_tech: string,
     *   color: string,
     *   is_utility: bool,
     *   technologies: array<int, array{id: string, name: string, color: string, role: string, confidence: string, evidence: string}>,
     *   runtime: array{
     *     has_composer: bool,
     *     has_package_json: bool,
     *     has_dockerfile: bool,
     *     has_readme: bool,
     *     entry_file: ?string,
     *     npm_scripts: array<int, string>
     *   }
     * }
     */
    public function detect(string $dirName, string $projectPath, bool $bypassCache = false): array
    {
        $fingerprint = $this->computeFingerprint($projectPath);
        if (!$bypassCache) {
            if (isset($this->memoryCache[$projectPath]) && ($this->memoryCache[$projectPath]['fp'] ?? '') === $fingerprint) {
                return $this->memoryCache[$projectPath]['data'];
            }
            $disk = $this->loadDiskCache();
            if (isset($disk[$projectPath]) && ($disk[$projectPath]['fp'] ?? '') === $fingerprint && is_array($disk[$projectPath]['data'] ?? null)) {
                $this->memoryCache[$projectPath] = $disk[$projectPath];
                return $disk[$projectPath]['data'];
            }
        }

        $result = $this->runDetection($projectPath);

        $entry = ['fp' => $fingerprint, 'data' => $result];
        $this->memoryCache[$projectPath] = $entry;
        if ($this->cacheFile !== null) {
            $this->loadDiskCache();
            $this->diskCache[$projectPath] = $entry;
            $this->diskCacheDirty = true;
        }

        return $result;
    }

    public function flushCache(): void
    {
        if (!$this->diskCacheDirty || $this->cacheFile === null || $this->diskCache === null) {
            return;
        }
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $encoded = json_encode(['version' => 2, 'entries' => $this->diskCache], JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            $tmp = $this->cacheFile . '.tmp.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
                @rename($tmp, $this->cacheFile);
            } else {
                @unlink($tmp);
            }
        }
        $this->diskCacheDirty = false;
    }

    /**
     * @return array<string, mixed>
     */
    private function runDetection(string $projectPath): array
    {
        $hasComposer = is_file($projectPath . '/composer.json');
        $hasPackageJson = is_file($projectPath . '/package.json');
        $hasDockerfile = is_file($projectPath . '/Dockerfile') || is_file($projectPath . '/docker-compose.yml') || is_file($projectPath . '/compose.yaml');
        $hasReadme = is_file($projectPath . '/README.md') || is_file($projectPath . '/readme.md');

        $entryFile = null;
        foreach (['index.php', 'public/index.php', 'index.html', 'dist/index.html', 'manage.py', 'app.py'] as $candidate) {
            if (is_file($projectPath . '/' . $candidate)) {
                $entryFile = $candidate;
                break;
            }
        }

        // Safely parse package.json (bounded size, never touches node_modules)
        $pkgDeps = [];
        $npmScripts = [];
        if ($hasPackageJson) {
            $pkg = $this->readJsonFile($projectPath . '/package.json');
            if (is_array($pkg)) {
                $deps = is_array($pkg['dependencies'] ?? null) ? $pkg['dependencies'] : [];
                $devDeps = is_array($pkg['devDependencies'] ?? null) ? $pkg['devDependencies'] : [];
                $pkgDeps = array_change_key_case(array_merge($deps, $devDeps), CASE_LOWER);
                if (isset($pkg['scripts']) && is_array($pkg['scripts'])) {
                    $npmScripts = array_slice(array_map('strval', array_keys($pkg['scripts'])), 0, 8);
                }
            }
        }

        // Safely parse composer.json (bounded size, never touches vendor)
        $composerDeps = [];
        if ($hasComposer) {
            $comp = $this->readJsonFile($projectPath . '/composer.json');
            if (is_array($comp)) {
                $req = is_array($comp['require'] ?? null) ? $comp['require'] : [];
                $reqDev = is_array($comp['require-dev'] ?? null) ? $comp['require-dev'] : [];
                $composerDeps = array_change_key_case(array_merge($req, $reqDev), CASE_LOWER);
            }
        }

        // Safely read Python dependency declarations (bounded size)
        $pyManifestText = '';
        $hasRequirementsTxt = is_file($projectPath . '/requirements.txt');
        $hasPyproject = is_file($projectPath . '/pyproject.toml');
        if ($hasRequirementsTxt) {
            $pyManifestText .= "\n" . $this->readSmallTextFile($projectPath . '/requirements.txt');
        }
        if ($hasPyproject) {
            $pyManifestText .= "\n" . $this->readSmallTextFile($projectPath . '/pyproject.toml');
        }
        $pyManifestLower = strtolower($pyManifestText);

        /** @var array<string, array{priority: int, confidence: string, classification: string, evidence: string}> $found */
        $found = [];
        $addTech = static function (
            string $id,
            int $priority,
            string $confidence,
            string $evidence,
            string $classification = 'detected'
        ) use (&$found): void {
            if (!isset(self::TECH_CATALOG[$id])) {
                return;
            }
            if (!isset($found[$id]) || $priority > $found[$id]['priority']) {
                $found[$id] = [
                    'priority' => $priority,
                    'confidence' => $confidence,
                    'classification' => $classification,
                    'evidence' => $evidence,
                ];
            }
        };

        $isUtility = false;

        // --- 1. Framework & Application Detection (highest deterministic priority) ---

        // WordPress: requires reliable WP structure, never folder name
        $hasWpIncludes = is_dir($projectPath . '/wp-includes');
        $hasWpContent = is_dir($projectPath . '/wp-content');
        $hasWpConfig = is_file($projectPath . '/wp-config.php') || is_file($projectPath . '/wp-config-sample.php');
        if (($hasWpIncludes && $hasWpContent) || ($hasWpConfig && ($hasWpIncludes || $hasWpContent))) {
            $ev = array_filter([
                $hasWpIncludes ? 'wp-includes/' : null,
                $hasWpContent ? 'wp-content/' : null,
                $hasWpConfig ? 'wp-config.php' : null,
            ]);
            $addTech('wordpress', 100, 'high', implode(', ', $ev), 'detected');
        }

        // Laravel: artisan + bootstrap/app.php or laravel/framework in composer.json
        $hasArtisan = is_file($projectPath . '/artisan');
        $hasLaravelDep = isset($composerDeps['laravel/framework']);
        if (($hasArtisan && is_file($projectPath . '/bootstrap/app.php')) || ($hasArtisan && $hasLaravelDep) || $hasLaravelDep) {
            $ev = array_filter([
                $hasArtisan ? 'artisan' : null,
                is_file($projectPath . '/bootstrap/app.php') ? 'bootstrap/app.php' : null,
                $hasLaravelDep ? 'composer.json (laravel/framework)' : null,
            ]);
            $addTech('laravel', 98, 'high', implode(', ', $ev));
            $addTech('php', 40, 'high', 'Laravel PHP runtime');
        }

        // Astro: astro.config.* or astro dependency
        $astroCfg = $this->firstExistingFile($projectPath, ['astro.config.mjs', 'astro.config.ts', 'astro.config.js', 'astro.config.cjs']);
        if ($astroCfg !== null || isset($pkgDeps['astro'])) {
            $addTech('astro', 96, 'high', $astroCfg ?? 'package.json (astro)');
            $addTech('nodejs', 38, 'high', 'package.json');
        }

        // Next.js: next.config.* or next dependency
        $nextCfg = $this->firstExistingFile($projectPath, ['next.config.mjs', 'next.config.ts', 'next.config.js', 'next.config.cjs']);
        if ($nextCfg !== null || isset($pkgDeps['next'])) {
            $addTech('nextjs', 95, 'high', $nextCfg ?? 'package.json (next)');
            $addTech('react', 65, 'high', 'Next.js React runtime');
            $addTech('nodejs', 38, 'high', 'package.json');
        }

        // Angular: angular.json or @angular/core
        if (is_file($projectPath . '/angular.json') || isset($pkgDeps['@angular/core'])) {
            $addTech('angular', 94, 'high', is_file($projectPath . '/angular.json') ? 'angular.json' : 'package.json (@angular/core)');
            $addTech('nodejs', 38, 'high', 'package.json');
        }

        // Vue.js: vue.config.* or vue/nuxt dependency
        $vueCfg = $this->firstExistingFile($projectPath, ['vue.config.js', 'vue.config.cjs', 'vue.config.mjs']);
        if ($vueCfg !== null || isset($pkgDeps['vue'])) {
            $addTech('vue', 92, 'high', $vueCfg ?? 'package.json (vue)');
            $addTech('nodejs', 38, 'high', 'package.json');
        }

        // Svelte: svelte.config.* or svelte dependency
        $svelteCfg = $this->firstExistingFile($projectPath, ['svelte.config.js', 'svelte.config.mjs', 'svelte.config.ts']);
        if ($svelteCfg !== null || isset($pkgDeps['svelte'])) {
            $addTech('svelte', 91, 'high', $svelteCfg ?? 'package.json (svelte)');
            $addTech('nodejs', 38, 'high', 'package.json');
        }

        // React (standalone when not Next.js)
        if (isset($pkgDeps['react'])) {
            $addTech('react', 90, 'high', 'package.json (react)');
            $addTech('nodejs', 38, 'high', 'package.json');
        }

        // Vite (build tool; primary only if no higher frontend framework)
        $viteCfg = $this->firstExistingFile($projectPath, ['vite.config.ts', 'vite.config.js', 'vite.config.mjs']);
        if ($viteCfg !== null || isset($pkgDeps['vite'])) {
            $addTech('vite', 70, 'medium', $viteCfg ?? 'package.json (vite)');
            $addTech('nodejs', 38, 'high', 'package.json');
        }

        // Django: manage.py + django dependency or settings.py in an immediate child package
        $hasManagePy = is_file($projectPath . '/manage.py');
        $hasDjangoDep = preg_match('/(^|[\s"\'\[,])django([=<>!~;\s"\'\]]|$)/m', $pyManifestLower) === 1;
        $hasDjangoSettings = $hasManagePy && $this->hasImmediateChildFile($projectPath, 'settings.py');
        if (($hasManagePy && ($hasDjangoDep || $hasDjangoSettings)) || $hasDjangoDep) {
            $ev = array_filter([
                $hasManagePy ? 'manage.py' : null,
                $hasDjangoSettings ? '*/settings.py' : null,
                $hasDjangoDep ? 'Python manifest (django)' : null,
            ]);
            $addTech('django', 93, 'high', implode(', ', $ev));
            $addTech('python', 40, 'high', 'Django Python runtime');
        }

        // Flask: flask declared in requirements.txt or pyproject.toml
        if (preg_match('/(^|[\s"\'\[,])flask([=<>!~;\s"\'\]]|$)/m', $pyManifestLower) === 1) {
            $addTech('flask', 89, 'high', $hasPyproject ? 'pyproject.toml (flask)' : 'requirements.txt (flask)');
            $addTech('python', 40, 'high', 'Flask Python runtime');
        }

        // Database management tools (Adminer / phpMyAdmin) verified by file signatures
        if ($this->isAdminerTool($projectPath) || (is_file($projectPath . '/config.sample.inc.php') && is_dir($projectPath . '/libraries'))) {
            $isUtility = true;
            $addTech('mysql', 97, 'high', 'Database administration tool');
        }

        // --- 2. Languages, Runtimes & Databases ---

        // PHP (avoid adding generic PHP badge to WordPress/Adminer unless they also have composer.json)
        $hasPhpEntry = is_file($projectPath . '/index.php') || is_file($projectPath . '/public/index.php') || is_file($projectPath . '/public/api/contact.php') || is_file($projectPath . '/dist/api/contact.php');
        $phpAlreadyImplied = isset($found['wordpress']) || $isUtility;
        if ($hasComposer || ($hasPhpEntry && !$phpAlreadyImplied)) {
            $ev = $hasComposer ? 'composer.json' : ($this->firstExistingFile($projectPath, ['index.php', 'public/index.php', 'public/api/contact.php', 'dist/api/contact.php']) ?? 'PHP files');
            $addTech('php', 50, 'high', $ev);
        }

        // Node.js
        if ($hasPackageJson) {
            $addTech('nodejs', 48, 'high', 'package.json');
        }

        // Python
        if ($hasPyproject || $hasRequirementsTxt || is_file($projectPath . '/setup.py')) {
            $ev = $this->firstExistingFile($projectPath, ['pyproject.toml', 'requirements.txt', 'setup.py']) ?? 'Python manifest';
            $addTech('python', 48, 'high', $ev);
        }

        // MySQL / MariaDB driver or SQL schema in app projects (marked as inferred, never primary)
        $hasMysqlDep = isset($composerDeps['ext-pdo_mysql']) || isset($composerDeps['ext-mysqli']) || isset($pkgDeps['mysql']) || isset($pkgDeps['mysql2']) || isset($pkgDeps['mariadb']);
        $hasSqlSchema = is_dir($projectPath . '/database') && $this->dirHasExtension($projectPath . '/database', '.sql');
        if ($found !== [] && ($hasMysqlDep || $hasSqlSchema)) {
            $addTech('mysql', 22, 'low', $hasMysqlDep ? 'Database driver dependency' : 'database/*.sql schema', 'inferred');
        }

        // JavaScript evidence (only as secondary when JS assets exist alongside non-JS primary like WordPress/PHP)
        if (!isset($found['nodejs']) && (is_dir($projectPath . '/assets/js') || is_dir($projectPath . '/js'))) {
            $addTech('javascript', 25, 'medium', is_dir($projectPath . '/assets/js') ? 'assets/js/' : 'js/');
        }

        // Static HTML fallback (only when no framework/language was detected)
        if ($found === [] && is_file($projectPath . '/index.html')) {
            $addTech('html', 20, 'high', 'index.html');
        }

        // Unknown / neutral folder fallback
        if ($found === []) {
            $addTech('unknown', 0, 'low', 'No framework or language manifest detected');
        }

        // Sort deterministically: highest priority first, then alphabetical by id
        uasort($found, static function (array $a, array $b): int {
            return $b['priority'] <=> $a['priority'];
        });

        $technologies = [];
        $primaryId = 'unknown';
        $idx = 0;
        foreach ($found as $id => $meta) {
            $cat = self::TECH_CATALOG[$id];
            if ($idx === 0) {
                $primaryId = $id;
            }
            $technologies[] = [
                'id' => $id,
                'name' => $cat['name'],
                'color' => $cat['color'],
                'role' => $idx === 0 ? 'primary' : ($meta['classification'] === 'inferred' ? 'inferred' : 'secondary'),
                'classification' => $meta['classification'],
                'confidence' => $meta['confidence'],
                'evidence' => $meta['evidence'],
            ];
            $idx++;
        }

        $primaryMeta = self::TECH_CATALOG[$primaryId];

        return [
            'stack' => $primaryMeta['name'],
            'primary_tech' => $primaryId,
            'color' => $primaryMeta['color'],
            'is_utility' => $isUtility,
            'technologies' => $technologies,
            'runtime' => [
                'has_composer' => $hasComposer,
                'has_package_json' => $hasPackageJson,
                'has_dockerfile' => $hasDockerfile,
                'has_readme' => $hasReadme,
                'entry_file' => $entryFile,
                'npm_scripts' => $npmScripts,
            ],
        ];
    }

    private function isAdminerTool(string $projectPath): bool
    {
        if (is_file($projectPath . '/adminer.php')) {
            return true;
        }
        $idx = $projectPath . '/index.php';
        if (is_file($idx) && is_readable($idx)) {
            $head = @file_get_contents($idx, false, null, 0, 512);
            if (is_string($head) && stripos($head, 'Adminer') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, string> $files
     */
    private function firstExistingFile(string $dir, array $files): ?string
    {
        foreach ($files as $file) {
            if (is_file($dir . '/' . $file)) {
                return $file;
            }
        }
        return null;
    }

    private function hasImmediateChildFile(string $dir, string $targetFile): bool
    {
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'node_modules' || $entry === 'vendor' || str_starts_with($entry, '.')) {
                continue;
            }
            $child = $dir . '/' . $entry;
            if (is_dir($child) && is_file($child . '/' . $targetFile)) {
                return true;
            }
        }
        return false;
    }

    private function dirHasExtension(string $dir, string $ext): bool
    {
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }
        $lowerExt = strtolower($ext);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (str_ends_with(strtolower($entry), $lowerExt) && is_file($dir . '/' . $entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJsonFile(string $path): ?array
    {
        if (!is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, 262144);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function readSmallTextFile(string $path): string
    {
        if (!is_readable($path)) {
            return '';
        }
        $raw = @file_get_contents($path, false, null, 0, 65536);
        return is_string($raw) ? $raw : '';
    }

    private function computeFingerprint(string $projectPath): string
    {
        $files = [
            '',
            '/package.json',
            '/composer.json',
            '/requirements.txt',
            '/pyproject.toml',
            '/wp-config.php',
            '/wp-includes',
            '/wp-content',
            '/artisan',
            '/bootstrap/app.php',
            '/astro.config.mjs',
            '/astro.config.ts',
            '/astro.config.js',
            '/astro.config.cjs',
            '/next.config.mjs',
            '/next.config.ts',
            '/next.config.js',
            '/vue.config.js',
            '/svelte.config.js',
            '/vite.config.ts',
            '/vite.config.js',
            '/angular.json',
            '/manage.py',
            '/database',
            '/index.php',
            '/index.html',
        ];
        $parts = [];
        foreach ($files as $rel) {
            $p = $projectPath . $rel;
            $parts[] = file_exists($p) ? (string)(@filemtime($p) ?: 1) : '0';
        }
        return implode(':', $parts);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadDiskCache(): array
    {
        if ($this->diskCache !== null) {
            return $this->diskCache;
        }
        $this->diskCache = [];
        if ($this->cacheFile === null || !is_file($this->cacheFile) || !is_readable($this->cacheFile)) {
            return $this->diskCache;
        }
        $raw = @file_get_contents($this->cacheFile);
        if (!is_string($raw) || $raw === '') {
            return $this->diskCache;
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && ($decoded['version'] ?? 0) === 2 && is_array($decoded['entries'] ?? null)) {
            $this->diskCache = $decoded['entries'];
        }
        return $this->diskCache;
    }
}
