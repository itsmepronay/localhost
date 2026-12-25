<?php
declare(strict_types=1);

namespace Localhost;

/**
 * Application configuration with safe defaults and optional local overrides.
 */
final class Config
{
    public string $workspaceRoot;
    public string $storageDir;
    public string $nginxSitesDir;
    public string $gitBinary;
    public string $timezone;
    public string $editorScheme;
    public string $editorName;
    public bool $allowRemoteAccess;
    public ?string $remoteAuthToken;
    /** @var array<int, string> */
    public array $excludedDirectories;
    /** @var array<int, array<string, mixed>> */
    public array $services;

    /**
     * @param array<string, mixed> $overrides
     */
    public function __construct(array $overrides = [])
    {
        $baseDir = dirname(__DIR__);
        $envWorkspace = getenv('LOCALHOST_WORKSPACE_ROOT');

        $this->workspaceRoot = rtrim((string)($overrides['workspace_root'] ?? ($envWorkspace !== false && $envWorkspace !== '' ? $envWorkspace : $baseDir)), '/');
        $this->storageDir = rtrim((string)($overrides['storage_dir'] ?? ($baseDir . '/storage')), '/');
        $this->nginxSitesDir = rtrim((string)($overrides['nginx_sites_dir'] ?? '/etc/nginx/sites-enabled'), '/');
        $this->gitBinary = (string)($overrides['git_binary'] ?? 'git');
        $this->timezone = (string)($overrides['timezone'] ?? 'Asia/Kolkata');
        $this->editorScheme = (string)($overrides['editor_scheme'] ?? 'vscode://file');
        $this->editorName = (string)($overrides['editor_name'] ?? 'VS Code');
        $this->allowRemoteAccess = (bool)($overrides['allow_remote_access'] ?? (getenv('LOCALHOST_ALLOW_REMOTE') === '1'));
        $envToken = getenv('LOCALHOST_AUTH_TOKEN');
        $this->remoteAuthToken = isset($overrides['remote_auth_token'])
            ? (string)$overrides['remote_auth_token']
            : ($envToken !== false && $envToken !== '' ? $envToken : null);

        $this->excludedDirectories = $overrides['excluded_directories'] ?? [
            'app',
            'views',
            'assets',
            'tests',
            'storage',
            'config',
            'vendor',
            'node_modules',
        ];

        $this->services = $overrides['services'] ?? [
            [
                'id' => 'nginx',
                'name' => 'Nginx',
                'type' => 'tcp_port',
                'host' => '127.0.0.1',
                'port' => 80,
                'description' => 'Local HTTP server listening on port 80',
            ],
            [
                'id' => 'php-fpm',
                'name' => 'PHP-FPM 8.3',
                'type' => 'unix_socket',
                'path' => '/run/php/php8.3-fpm.sock',
                'description' => 'FastCGI process manager Unix socket',
            ],
            [
                'id' => 'mysql',
                'name' => 'MySQL / MariaDB',
                'type' => 'tcp_port',
                'host' => '127.0.0.1',
                'port' => 3306,
                'description' => 'Local relational database on port 3306',
            ],
        ];
    }

    public static function load(?string $localConfigPath = null): self
    {
        $path = $localConfigPath ?? (dirname(__DIR__) . '/config.local.php');
        $overrides = [];
        if (is_file($path) && is_readable($path)) {
            $loaded = include $path;
            if (is_array($loaded)) {
                $overrides = $loaded;
            }
        }
        return new self($overrides);
    }
}
