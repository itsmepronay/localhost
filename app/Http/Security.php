<?php
declare(strict_types=1);

namespace Localhost\Http;

use Localhost\Config;

/**
 * Localhost-only access control, security headers, and CSRF protection.
 */
final class Security
{
    public static function isLoopbackIp(?string $ip): bool
    {
        if ($ip === null || $ip === '') {
            return PHP_SAPI === 'cli';
        }
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }
        if (str_starts_with($ip, '127.')) {
            return true;
        }
        if (str_starts_with($ip, '::ffff:127.')) {
            return true;
        }
        return false;
    }

    public static function isRequestAuthorized(Config $config, array $server): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }

        $remoteAddr = (string)($server['REMOTE_ADDR'] ?? '');
        if (self::isLoopbackIp($remoteAddr)) {
            return true;
        }

        if (!$config->allowRemoteAccess) {
            return false;
        }

        if ($config->remoteAuthToken === null || $config->remoteAuthToken === '') {
            return false;
        }

        $header = (string)($server['HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return hash_equals($config->remoteAuthToken, trim($m[1]));
        }

        return false;
    }

    public static function sendSecurityHeaders(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
    }

    public static function getCsrfToken(): string
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
            @session_start([
                'cookie_httponly' => true,
                'cookie_samesite' => 'Strict',
            ]);
        }

        if (empty($_SESSION['localhost_csrf']) || !is_string($_SESSION['localhost_csrf'])) {
            $_SESSION['localhost_csrf'] = bin2hex(random_bytes(24));
        }

        return $_SESSION['localhost_csrf'];
    }

    public static function verifyCsrfToken(?string $provided, ?string $expected = null): bool
    {
        if ($provided === null || $provided === '') {
            return false;
        }
        $target = $expected ?? (is_string($_SESSION['localhost_csrf'] ?? null) ? $_SESSION['localhost_csrf'] : '');
        if ($target === '') {
            return false;
        }
        return hash_equals($target, $provided);
    }

    /**
     * Validate that a target path stays strictly inside the workspace root.
     */
    public static function isPathInsideWorkspace(string $workspaceRoot, string $candidatePath): bool
    {
        $realRoot = realpath($workspaceRoot);
        $realCandidate = realpath($candidatePath);
        if ($realRoot === false || $realCandidate === false) {
            return false;
        }
        $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($realCandidate, $prefix);
    }
}
