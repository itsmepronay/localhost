<?php
declare(strict_types=1);

namespace Localhost;

/**
 * Discovers custom Nginx virtual hosts mapped to subdirectories of the workspace.
 */
final class NginxVhostDiscovery
{
    public function __construct(private readonly string $sitesDir)
    {
    }

    /**
     * @return array<string, string> Map of top-level folder name => http://vhost/
     */
    public function discover(string $workspaceRoot): array
    {
        $map = [];
        if ($this->sitesDir === '' || !is_dir($this->sitesDir) || !is_readable($this->sitesDir)) {
            return $map;
        }

        $files = @scandir($this->sitesDir);
        if (!is_array($files)) {
            return $map;
        }

        $normalizedRoot = rtrim($workspaceRoot, '/') . '/';

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $fullPath = $this->sitesDir . '/' . $file;
            if (!is_file($fullPath) || !is_readable($fullPath)) {
                continue;
            }
            $content = @file_get_contents($fullPath);
            if (!is_string($content) || $content === '') {
                continue;
            }

            foreach ($this->parseServerBlocks($content, $normalizedRoot) as $folder => $url) {
                if (!isset($map[$folder])) {
                    $map[$folder] = $url;
                }
            }
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    public function parseServerBlocks(string $content, string $normalizedWorkspaceRoot): array
    {
        $map = [];
        $blocks = preg_split('/\bserver\s*\{/', $content);
        if (!is_array($blocks)) {
            return $map;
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

            $scheme = preg_match('/\blisten\s+[^;]*443\b/', $clean) ? 'https' : 'http';
            $rootPath = rtrim(trim($rootMatch[1]), '/');
            if (str_starts_with($rootPath, $normalizedWorkspaceRoot)) {
                $relative = substr($rootPath, strlen($normalizedWorkspaceRoot));
                $topFolder = explode('/', $relative)[0] ?? '';
                if ($topFolder !== '' && !isset($map[$topFolder])) {
                    $map[$topFolder] = $scheme . '://' . $primaryHost . '/';
                }
            }
        }

        return $map;
    }
}
