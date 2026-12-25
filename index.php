<?php
declare(strict_types=1);

/**
 * Localhost — Developer Command Center
 * Modular front controller for HTML view, JSON workspace API,
 * service health endpoint, and CSRF-protected preference updates.
 */

require_once __DIR__ . '/app/Config.php';
require_once __DIR__ . '/app/Http/Security.php';
require_once __DIR__ . '/app/Http/Response.php';
require_once __DIR__ . '/app/ProjectDetector.php';
require_once __DIR__ . '/app/NginxVhostDiscovery.php';
require_once __DIR__ . '/app/GitInspector.php';
require_once __DIR__ . '/app/PreferencesStore.php';
require_once __DIR__ . '/app/ServiceMonitor.php';
require_once __DIR__ . '/app/WorkspaceScanner.php';

use Localhost\Config;
use Localhost\GitInspector;
use Localhost\Http\Response;
use Localhost\Http\Security;
use Localhost\NginxVhostDiscovery;
use Localhost\PreferencesStore;
use Localhost\ProjectDetector;
use Localhost\ServiceMonitor;
use Localhost\WorkspaceScanner;

$config = Config::load();
date_default_timezone_set($config->timezone);

Security::sendSecurityHeaders();

if (!Security::isRequestAuthorized($config, $_SERVER)) {
    Response::json([
        'ok' => false,
        'error' => 'Access denied. Localhost Command Center is restricted to loopback addresses by default.',
    ], 403);
    exit;
}

$csrfToken = Security::getCsrfToken();
$preferencesStore = new PreferencesStore($config->storageDir);
$serviceMonitor = new ServiceMonitor($config->services);

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
$format = isset($_GET['format']) && is_string($_GET['format']) ? $_GET['format'] : '';

// POST /?action=preferences — update per-project preferences (CSRF protected)
if ($method === 'POST' && $action === 'preferences') {
    $providedCsrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!Security::verifyCsrfToken(is_string($providedCsrf) ? $providedCsrf : null)) {
        Response::json(['ok' => false, 'error' => 'Invalid or missing CSRF token.'], 403);
        exit;
    }

    $rawBody = file_get_contents('php://input');
    if (!is_string($rawBody) || strlen($rawBody) > 16384) {
        Response::json(['ok' => false, 'error' => 'Request payload too large or invalid.'], 413);
        exit;
    }
    $payload = json_decode($rawBody, true);
    if (!is_array($payload) || !isset($payload['project']) || !is_string($payload['project'])) {
        Response::json(['ok' => false, 'error' => 'Invalid request payload.'], 400);
        exit;
    }

    $projectName = $payload['project'];
    if (
        $projectName === '' ||
        str_starts_with($projectName, '.') ||
        str_contains($projectName, '/') ||
        str_contains($projectName, '\\') ||
        in_array($projectName, $config->excludedDirectories, true)
    ) {
        Response::json(['ok' => false, 'error' => 'Invalid or restricted project identifier.'], 400);
        exit;
    }

    $candidatePath = $config->workspaceRoot . DIRECTORY_SEPARATOR . $projectName;
    if (!is_dir($candidatePath) || !Security::isPathInsideWorkspace($config->workspaceRoot, $candidatePath)) {
        Response::json(['ok' => false, 'error' => 'Project does not exist inside the configured workspace.'], 404);
        exit;
    }

    $prefInput = isset($payload['preferences']) && is_array($payload['preferences']) ? $payload['preferences'] : [];
    $result = $preferencesStore->updateProject($projectName, $prefInput);
    Response::json($result, $result['ok'] ? 200 : 400);
    exit;
}

// GET /?action=services — independent lightweight service health check
if ($method === 'GET' && $action === 'services') {
    Response::json([
        'ok' => true,
        'services' => $serviceMonitor->checkAll(),
    ]);
    exit;
}

$scanner = new WorkspaceScanner(
    $config,
    new ProjectDetector($config->storageDir),
    new GitInspector($config->gitBinary),
    new NginxVhostDiscovery($config->nginxSitesDir),
    $preferencesStore
);

$bypassCache = isset($_GET['refresh']) && $_GET['refresh'] === '1';
$workspace = $scanner->scan($bypassCache);
$services = $serviceMonitor->checkAll();

// GET /?format=json or /?action=workspace
if ($format === 'json' || $action === 'workspace') {
    $workspace['services'] = $services;
    Response::json($workspace);
    exit;
}

// Render HTML dashboard
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

$initialPayload = $workspace;
$initialPayload['services'] = $services;
$initialPayload['csrf_token'] = $csrfToken;

require __DIR__ . '/views/layout.php';
