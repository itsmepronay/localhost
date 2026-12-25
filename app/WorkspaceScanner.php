<?php
declare(strict_types=1);

namespace Localhost;

use Localhost\Http\Security;

/**
 * Orchestrates safe workspace scanning, project detection, Git inspection,
 * Nginx vhost mapping, and user preference merging.
 */
final class WorkspaceScanner
{
    public function __construct(
        private readonly Config $config,
        private readonly ProjectDetector $detector,
        private readonly GitInspector $gitInspector,
        private readonly NginxVhostDiscovery $vhostDiscovery,
        private readonly PreferencesStore $preferencesStore
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function scan(bool $bypassCache = false): array
    {
        $workspaceRoot = $this->config->workspaceRoot;
        $realRoot = realpath($workspaceRoot);
        $vhosts = $this->vhostDiscovery->discover($workspaceRoot);
        $allPrefs = $this->preferencesStore->all();
        $defaultPref = $this->preferencesStore->defaultPreference();
        $excludedLookup = array_flip($this->config->excludedDirectories);

        $projects = [];
        $utilities = [];
        $stacks = [];
        $scanError = null;

        if ($realRoot === false || !is_dir($realRoot) || !is_readable($realRoot)) {
            $scanError = 'Workspace directory is missing or not readable.';
        } else {
            $entries = @scandir($realRoot);
            if (!is_array($entries)) {
                $scanError = 'Failed to list workspace directory.';
            } else {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                        continue;
                    }
                    if (isset($excludedLookup[$entry])) {
                        continue;
                    }

                    $fullPath = $realRoot . DIRECTORY_SEPARATOR . $entry;
                    if (!is_dir($fullPath)) {
                        continue;
                    }
                    if (!Security::isPathInsideWorkspace($realRoot, $fullPath)) {
                        continue;
                    }

                    $readable = is_readable($fullPath);
                    $mtime = @filemtime($fullPath) ?: 0;
                    $hasCustomVhost = isset($vhosts[$entry]);
                    $url = $hasCustomVhost ? $vhosts[$entry] : '/' . rawurlencode($entry) . '/';
                    $displayUrl = $hasCustomVhost
                        ? (string)preg_replace('#^https?://#', '', rtrim($vhosts[$entry], '/'))
                        : '/' . $entry . '/';

                    if ($readable) {
                        $detected = $this->detector->detect($entry, $fullPath, $bypassCache);
                        $git = $this->gitInspector->inspect($fullPath);
                    } else {
                        $detected = [
                            'stack' => 'Unreadable',
                            'primary_tech' => 'unknown',
                            'color' => '#EF4444',
                            'is_utility' => false,
                            'technologies' => [
                                [
                                    'id' => 'unknown',
                                    'name' => 'Unreadable',
                                    'color' => '#EF4444',
                                    'role' => 'primary',
                                    'confidence' => 'low',
                                    'evidence' => 'Directory permissions prevent inspection',
                                ],
                            ],
                            'runtime' => [
                                'has_composer' => false,
                                'has_package_json' => false,
                                'has_dockerfile' => false,
                                'has_readme' => false,
                                'entry_file' => null,
                                'npm_scripts' => [],
                            ],
                        ];
                        $git = null;
                    }

                    $pref = $allPrefs[$entry] ?? $defaultPref;
                    $lastActivityTs = ($git !== null && isset($git['last_push']['timestamp']))
                        ? (int)$git['last_push']['timestamp']
                        : $mtime;

                    $editorUrl = $this->config->editorScheme !== ''
                        ? rtrim($this->config->editorScheme, '/') . '/' . ltrim(str_replace('%2F', '/', rawurlencode($fullPath)), '/')
                        : null;

                    $item = [
                        'name' => $entry,
                        'display_name' => $pref['alias'] !== '' ? $pref['alias'] : $entry,
                        'path' => $fullPath,
                        'readable' => $readable,
                        'url' => $url,
                        'display_url' => $displayUrl,
                        'has_vhost' => $hasCustomVhost,
                        'stack' => $detected['stack'],
                        'primary_tech' => $detected['primary_tech'],
                        'stack_color' => $detected['color'],
                        'technologies' => $detected['technologies'],
                        'is_utility' => $detected['is_utility'],
                        'runtime' => $detected['runtime'],
                        'mtime' => $mtime,
                        'last_activity_ts' => $lastActivityTs,
                        'has_git' => $git !== null,
                        'git' => $git,
                        'preferences' => $pref,
                        'actions' => [
                            'editor_name' => $this->config->editorName,
                            'editor_url' => $editorUrl,
                            'terminal_cmd' => 'cd ' . escapeshellarg($fullPath),
                        ],
                    ];

                    $stacks[$detected['stack']] = ($stacks[$detected['stack']] ?? 0) + 1;
                    if ($detected['is_utility']) {
                        $utilities[] = $item;
                    }
                    $projects[] = $item;
                }
            }
        }

        // Default sort: pinned first, then active over archived, then Git repos by recent push/activity
        usort($projects, static function (array $a, array $b): int {
            $aPin = $a['preferences']['pinned'] ? 1 : 0;
            $bPin = $b['preferences']['pinned'] ? 1 : 0;
            if ($aPin !== $bPin) {
                return $bPin <=> $aPin;
            }
            $aArch = $a['preferences']['status'] === 'archived' ? 1 : 0;
            $bArch = $b['preferences']['status'] === 'archived' ? 1 : 0;
            if ($aArch !== $bArch) {
                return $aArch <=> $bArch;
            }
            if ($a['is_utility'] !== $b['is_utility']) {
                return $a['is_utility'] <=> $b['is_utility'];
            }
            if ($a['has_git'] !== $b['has_git']) {
                return $b['has_git'] <=> $a['has_git'];
            }
            return $b['last_activity_ts'] <=> $a['last_activity_ts'];
        });

        $gitCount = 0;
        $attentionCount = 0;
        $favoritesCount = 0;
        $archivedCount = 0;
        $vhostCount = 0;

        foreach ($projects as $p) {
            if ($p['has_git']) {
                $gitCount++;
                if (!empty($p['git']['needs_attention'])) {
                    $attentionCount++;
                }
            } elseif (!$p['readable']) {
                $attentionCount++;
            }
            if (!empty($p['preferences']['favorite'])) {
                $favoritesCount++;
            }
            if (($p['preferences']['status'] ?? 'active') === 'archived') {
                $archivedCount++;
            }
            if ($p['has_vhost']) {
                $vhostCount++;
            }
        }

        ksort($stacks);

        return [
            'root' => $workspaceRoot,
            'host' => $_SERVER['HTTP_HOST'] ?? 'localhost',
            'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'git_available' => $this->gitInspector->isGitAvailable(),
            'preferences_writable' => $this->preferencesStore->isWritable(),
            'scan_error' => $scanError,
            'generated_at' => time(),
            'counts' => [
                'total' => count($projects),
                'git' => $gitCount,
                'attention' => $attentionCount,
                'favorites' => $favoritesCount,
                'archived' => $archivedCount,
                'vhosts' => $vhostCount,
            ],
            'stacks' => $stacks,
            'utilities' => $utilities,
            'projects' => $projects,
        ];
    }
}
